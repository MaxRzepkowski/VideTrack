<?php

namespace App\Suggestions;

use App\Catalog\CardSnapshot;
use App\Catalog\Creators\PersonMetadata;
use App\Catalog\Creators\SelfAppearance;
use App\Catalog\Data\MediaSummary;
use App\Catalog\Department;
use App\Catalog\MediaKind;
use App\Catalog\Sets\SetStore;
use App\Models\CatalogSetTitle;
use App\Models\LibraryEntry;
use App\Models\Person;
use App\Models\User;
use App\Suggestions\Data\Craft;
use App\Suggestions\Data\PersonStanding;
use App\Suggestions\Data\PersonWork;
use App\Support\Numbers;
use App\Support\Payload;
use App\Support\QueryRow;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * What the shelves about people share: who the user keeps coming back to in
 * a craft (from the credits of the films stored here), and what of those
 * people's fetched filmographies the user has not seen. Films only: a show's
 * credits are per episode, and "the director of a show" names nobody.
 */
final readonly class PeopleWork
{
    public function __construct(
        private SetStore $sets,
        private SuggestionFilter $filter,
    ) {}

    /**
     * Everyone credited in the craft on a film the user has finished, with
     * how many such films and how the user rated them.
     *
     * @return list<PersonStanding>
     */
    public function standings(User $user, Craft $craft, int $minRated = 0): array
    {
        // Crew jobs are already filtered, so collapse them per film. Cast
        // credits need their character names until self appearances are out.
        $acting = $craft->department === Department::Acting;
        $films = DB::table('credits')
            ->join('media_items', 'media_items.id', '=', 'credits.media_item_id')
            ->whereIn('media_items.id', LibraryEntry::query()->finishedTitlesOf($user)->select('media_item_id'))
            ->where('media_items.type', MediaKind::Movie->value)
            ->where('credits.department', $craft->department->value)
            ->when($craft->roles !== null, fn (Builder $query) => $query->whereIn('credits.role', $craft->roles ?? []))
            ->when($craft->maxBilling !== null, fn (Builder $query) => $query->where('credits.order', '<', $craft->maxBilling))
            ->select('credits.person_id', 'media_items.id as media_item_id')
            ->when($acting, fn (Builder $query) => $query->addSelect('credits.role'))
            ->distinct();

        $query = Person::query()
            ->joinSub($films, 'films', 'people.id', '=', 'films.person_id')
            ->leftJoin('ratings', fn (JoinClause $join) => $join
                ->on('ratings.media_item_id', '=', 'films.media_item_id')
                ->where('ratings.user_id', '=', $user->id))
            ->groupBy('people.id', 'people.provider', 'people.provider_ref');

        // A person short of the minimum even before checking their roles
        // cannot qualify. Keep their filmography out of the PHP pass.
        if ($minRated > 0) {
            $query->havingRaw('count(distinct ratings.media_item_id) >= ?', [$minRated]);
        }

        if ($acting) {
            return $this->actors($query, $user->preferredLocale(), $minRated);
        }

        $rows = $query->toBase()->get([
            'people.provider',
            'people.provider_ref',
            DB::raw('count(*) as finished'),
            DB::raw('count(ratings.id) as rated'),
            DB::raw('coalesce(sum(ratings.rating), 0) as rating_sum'),
        ]);

        $standings = [];

        foreach ($rows as $row) {
            $standings[] = new PersonStanding(
                QueryRow::text($row, 'provider'),
                QueryRow::text($row, 'provider_ref'),
                QueryRow::int($row, 'finished'),
                QueryRow::int($row, 'rated'),
                QueryRow::int($row, 'rating_sum'),
            );
        }

        return $standings;
    }

    /**
     * A film can credit both a character and a self appearance. Keep each
     * role until it has been checked against the actor's names, then count
     * the film once. Unrated films still count as finished.
     *
     * @param  EloquentBuilder<Person>  $query
     * @return list<PersonStanding>
     */
    private function actors(EloquentBuilder $query, string $locale, int $minRated): array
    {
        $rows = $query->select('people.provider', 'people.provider_ref', 'people.name', 'people.metadata')
            ->selectRaw("json_group_array(json_object('id', films.media_item_id, 'role', films.role, 'rating', ratings.rating)) as appearances")
            ->cursor();

        $standings = [];
        foreach ($rows as $row) {
            $names = [$row->name, ...PersonMetadata::fromStored($row->metadata)->alsoKnownAs];
            $appearances = json_decode(QueryRow::text($row, 'appearances'), true, flags: JSON_THROW_ON_ERROR);
            $films = [];
            foreach (Payload::rows($appearances) as $credit) {
                if (! SelfAppearance::is(Payload::string($credit, 'role'), $names, $locale)) {
                    $films[Numbers::intOrFail($credit['id'])] = Payload::int($credit, 'rating');
                }
            }

            $ratings = array_filter($films, fn (?int $rating): bool => $rating !== null);
            if ($films !== [] && count($ratings) >= $minRated) {
                $standings[] = new PersonStanding($row->provider, $row->provider_ref, count($films), count($ratings), array_sum($ratings));
            }
        }

        return $standings;
    }

    /** The user's average rating of the films they rated; null before the first. */
    public function ownAverage(User $user): ?float
    {
        return Numbers::float(DB::table('ratings')
            ->join('media_items', 'media_items.id', '=', 'ratings.media_item_id')
            ->where('ratings.user_id', $user->id)
            ->where('media_items.type', MediaKind::Movie->value)
            ->avg('ratings.rating'));
    }

    /**
     * Each person's films in the craft, as their fetched filmography lists
     * them, against what the user has seen. People whose filmography is not
     * fetched yet are left out; so are titles too little known to count.
     *
     * @param  list<PersonStanding>  $people
     * @return list<PersonWork>
     */
    public function work(User $viewer, string $locale, array $people, Craft $craft): array
    {
        $minVotes = config()->integer('tracker.suggestions.min_votes');
        // A filmography holds every credit; only the craft's films that are
        // known widely enough are read.
        $sets = $this->sets->read(
            array_map(fn (PersonStanding $person) => $person->filmography(), $people),
            $locale,
            fn ($credits) => $credits
                ->where('type', MediaKind::Movie->value)
                ->where('department', $craft->department->value)
                ->where('votes', '>=', $minVotes),
        );
        $aliases = $this->aliases($people);
        $films = [];

        foreach ($people as $person) {
            $set = $sets[$person->filmography()->id()] ?? null;

            if ($set === null || $set->name === null) {
                continue;
            }

            $own = [];

            foreach ($set->titles as $credit) {
                if ($this->counts($credit, $craft, $minVotes) && ! SelfAppearance::is($credit->role, [$set->name, ...($aliases["{$person->provider}:{$person->ref}"] ?? [])], $locale)) {
                    $own[$credit->ref] = CardSnapshot::of($credit);
                }
            }

            $films[] = [$person, $set->name, $set->poster_path, array_values($own)];
        }

        $standings = $this->filter->standings($viewer, array_merge([], ...array_column($films, 3)));
        $work = [];

        foreach ($films as [$person, $name, $photo, $own]) {
            $out = array_values(array_filter($own, $standings->isOut(...)));

            $work[] = new PersonWork(
                standing: $person,
                name: $name,
                photoPath: $photo,
                finished: count(array_filter($out, $standings->hasFinished(...))),
                total: count($out),
                missing: array_values(array_filter($out, $standings->isSuggestible(...))),
            );
        }

        return $work;
    }

    /**
     * The other names each person goes by, where their page was stored: a
     * credit under one of them is the person as themselves, as the bell on
     * a followed person reads it.
     *
     * @param  list<PersonStanding>  $people
     * @return array<string, list<string>> provider:ref => names
     */
    private function aliases(array $people): array
    {
        $refsByProvider = [];

        foreach ($people as $person) {
            $refsByProvider[$person->provider][] = $person->ref;
        }

        $aliases = [];

        foreach ($refsByProvider as $provider => $refs) {
            foreach (Person::query()->where('provider', $provider)->whereIn('provider_ref', $refs)->get(['provider_ref', 'metadata']) as $row) {
                $aliases["{$provider}:{$row->provider_ref}"] = PersonMetadata::fromStored($row->metadata)->alsoKnownAs;
            }
        }

        return $aliases;
    }

    private function counts(CatalogSetTitle $credit, Craft $craft, int $minVotes): bool
    {
        return $credit->type === MediaKind::Movie->value
            && $credit->department === $craft->department
            && ($craft->roles === null || in_array($credit->role, $craft->roles, true))
            && ($craft->maxBilling === null || ($credit->billing !== null && $credit->billing < $craft->maxBilling))
            && ($credit->votes ?? 0) >= $minVotes;
    }

    /**
     * The newest first: what a person made lately is what a reader meets first.
     *
     * @param  list<MediaSummary>  $films
     * @return list<MediaSummary>
     */
    public function newestFirst(array $films): array
    {
        usort($films, fn (MediaSummary $a, MediaSummary $b): int => [$b->releaseDate, $a->title] <=> [$a->releaseDate, $b->title]);

        return $films;
    }
}
