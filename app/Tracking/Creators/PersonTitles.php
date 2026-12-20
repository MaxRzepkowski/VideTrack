<?php

namespace App\Tracking\Creators;

use App\Accounts\Preferences\PersonFollowScope;
use App\Catalog\Creators\CreatorPages;
use App\Catalog\Creators\CreatorRef;
use App\Catalog\Creators\PersonRecords;
use App\Catalog\Creators\SelfAppearance;
use App\Catalog\Data\PersonCredit;
use App\Catalog\Department;
use App\Catalog\MatureChoices;
use App\Models\User;
use App\Notifications\MediaEventType;
use App\Tracking\Data\CreatorTitle;
use App\Tracking\Data\CreatorTitles;

/**
 * A followed person's titles: their own work only — acting, directing,
 * writing, and on Hardcover authorship, so a followed author feeds upcoming
 * books the way a followed actor feeds films — and never a title they appear
 * in as themselves (talk shows, ceremonies, documentaries).
 */
final readonly class PersonTitles implements CreatorTitleSource
{
    private const CORE_DEPARTMENTS = [Department::Acting, Department::Directing, Department::Writing, Department::Author];

    public function __construct(
        private CreatorPages $pages,
        private PersonRecords $records,
    ) {}

    public function read(CreatorRef $creator, string $locale): ?CreatorTitles
    {
        if (! $this->pages->serves($creator)) {
            return null;
        }

        // What a followed person announces is the same for every follower.
        $details = $this->pages->person($creator, $locale, MatureChoices::shared());

        // The daily sweep is where a followed person's row gets its full set
        // of columns, not just the name it was created with; the person page
        // falls back to them when the provider is unreachable.
        $this->records->fromDetails($creator->provider, $creator->ref, $details);

        $names = [$details->name, ...$details->alsoKnownAs];
        $key = fn (PersonCredit $credit): string => "{$credit->media->type}:{$credit->media->ref}";

        // One "as themselves" credit disqualifies the whole title: a
        // documentary about a director that also lists them as its director
        // stays out.
        $selfAppearances = [];

        foreach ($details->credits as $credit) {
            if (SelfAppearance::is($credit->role, $names, $locale)) {
                $selfAppearances[$key($credit)] = true;
            }
        }

        $credits = array_values(array_filter(
            $details->credits,
            fn (PersonCredit $credit): bool => in_array($credit->department, self::CORE_DEPARTMENTS, true) && ! isset($selfAppearances[$key($credit)]),
        ));

        return new CreatorTitles(
            name: $details->name,
            credits: array_map(fn (PersonCredit $credit): CreatorTitle => new CreatorTitle($credit->media, $credit->department), $credits),
            creditedKeys: array_fill_keys(array_map($key, $details->credits), true),
            mainScope: $details->knownForDepartment,
        );
    }

    /**
     * The follower's scope preference picks the person's main field alone —
     * every core department when the provider reports something outside them
     * (Production) or nothing at all (Hardcover) — or every core department.
     */
    public function scopesFor(User $follower, CreatorRef $creator, CreatorTitles $titles): array
    {
        if ($follower->preferences->personFollowScope() === PersonFollowScope::All || ! in_array($titles->mainScope, self::CORE_DEPARTMENTS, true)) {
            return self::CORE_DEPARTMENTS;
        }

        return [$titles->mainScope];
    }

    public function announcement(): MediaEventType
    {
        return MediaEventType::PersonNewTitle;
    }
}
