<?php

namespace App\Accounts\Data;

/** What the profile form does to the account's portrait: puts a new one in its place, or takes it away. */
final readonly class AvatarChange
{
    /**
     * @param  string|null  $upload  the uploaded file on disk; null when the portrait is taken away
     */
    public function __construct(public ?string $upload) {}
}
