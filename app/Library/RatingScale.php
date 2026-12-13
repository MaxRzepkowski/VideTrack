<?php

namespace App\Library;

/** The scale a score is given on — one place for the requests, the scrobble webhooks and the imports. */
final class RatingScale
{
    public const MIN = 1;

    public const MAX = 10;

    /** The stars a five-star service gives. */
    public const STARS = 5;

    /** The top of a score out of a hundred. */
    private const PERCENT = 100;

    public static function holds(int $rating): bool
    {
        return $rating >= self::MIN && $rating <= self::MAX;
    }

    /**
     * A score in stars as a file writes it ("4.5", "5.0", quarter stars too);
     * null for a blank, a zero (most services' "unrated") or anything off
     * the five stars. The smallest fraction is the bottom of the scale.
     */
    public static function readStars(string $value): ?int
    {
        $number = self::written($value);

        return $number === null ? null : self::stars($number);
    }

    /**
     * A score in stars a service sends as a number (4.5); null for none, a
     * zero (unrated) or anything off the five stars.
     */
    public static function stars(?float $stars): ?int
    {
        if ($stars === null || $stars <= 0 || $stars > self::STARS) {
            return null;
        }

        return max(self::MIN, self::fromStars($stars));
    }

    /** A score already on this scale as a file writes it ("8", "7.0"); null when it is off the scale. */
    public static function readPoints(string $value): ?int
    {
        $number = self::written($value);

        if ($number === null) {
            return null;
        }

        $rating = (int) round($number);

        return self::holds($rating) ? $rating : null;
    }

    /**
     * A score out of 100 as a file writes it ("85"), to the nearest point
     * and never below the bottom of the scale; null for a blank, a zero
     * (unrated) or anything past 100.
     */
    public static function readPercent(string $value): ?int
    {
        $number = self::written($value);

        return $number === null ? null : self::percent($number);
    }

    /**
     * A score out of 100 a service sends as a number; null for none, a zero
     * (unrated) or anything past 100.
     */
    public static function percent(?float $score): ?int
    {
        if ($score === null || $score <= 0 || $score > self::PERCENT) {
            return null;
        }

        return max(self::MIN, (int) round($score * self::MAX / self::PERCENT));
    }

    /** A score of 1–5 stars on this scale: each star is two points. */
    public static function fromStars(float $stars): int
    {
        return (int) round($stars * (self::MAX / self::STARS));
    }

    /**
     * A score as whole stars, the half points rounded up: 1 and 2 are one
     * star, 9 and 10 five. Read back with {@see fromStars()}, an even score
     * returns unchanged.
     */
    public static function toStars(int $rating): int
    {
        return (int) ceil($rating / (self::MAX / self::STARS));
    }

    /**
     * A score as a file writes it, with a decimal comma too ("4,25"), as a
     * spreadsheet saving with `;` between fields does. A comma before three
     * digits ("1,000") may be grouping thousands, so it is not read.
     */
    private static function written(string $value): ?float
    {
        $value = trim($value);

        if (preg_match('/^\d+,\d{1,2}$/', $value) === 1) {
            $value = str_replace(',', '.', $value);
        }

        return is_numeric($value) ? (float) $value : null;
    }
}
