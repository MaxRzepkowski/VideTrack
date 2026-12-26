<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A notification keeps the card of what it told of, and the card names the
 * followed creators behind the title: once in one line of text, now as a list,
 * so the API answers one shape for old and new alike. The old line becomes a
 * list of one: a name may hold a comma of its own, so the line cannot be told
 * apart into names.
 *
 * `down()` joins each list back into a line.
 */
return new class extends Migration
{
    private const BATCH = 500;

    private const TEXT = '"(?:[^"\\\\]|\\\\.)*"';

    public function up(): void
    {
        $this->rewrite('/"followedVia":('.self::TEXT.')/', fn (string $line): string => "[{$line}]");
    }

    public function down(): void
    {
        $this->rewrite('/"followedVia":(\['.self::TEXT.'(?:,'.self::TEXT.')*\])/', function (string $list): string {
            $names = json_decode($list, associative: true, flags: JSON_THROW_ON_ERROR);

            return json_encode(implode(', ', is_array($names) ? array_filter($names, is_string(...)) : []), JSON_THROW_ON_ERROR);
        });
    }

    /**
     * Rewrites the value alone, in place, so every other byte of the stored card stays.
     *
     * @param  Closure(string): string  $value
     */
    private function rewrite(string $pattern, Closure $value): void
    {
        DB::table('notifications')
            ->where('data', 'like', '%"followedVia":%')
            ->select(['id', 'data'])
            ->chunkById(self::BATCH, function (Collection $notifications) use ($pattern, $value): void {
                foreach ($notifications as $notification) {
                    if (! is_string($notification->data)) {
                        continue;
                    }

                    $data = preg_replace_callback($pattern, fn (array $match): string => '"followedVia":'.$value($match[1]), $notification->data);

                    if ($data === null) {
                        throw new RuntimeException('A stored notification could not be rewritten: '.preg_last_error_msg());
                    }

                    if ($data !== $notification->data) {
                        DB::table('notifications')->where('id', $notification->id)->update(['data' => $data]);
                    }
                }
            });
    }
};
