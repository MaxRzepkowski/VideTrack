<?php

use App\Catalog\MediaRef;
use App\Http\Resources\Api\V1\UserResource;
use App\Library\Data\UserMediaState;
use App\Support\OpenApi\DescribedWireShape;
use Dedoc\Scramble\Infer\Extensions\Event\MethodCallEvent;
use Dedoc\Scramble\Infer\Scope\GlobalScope;
use Dedoc\Scramble\Infer\UnresolvableArgumentTypeBag;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Support\Collection;
use Tests\Fixtures\WireShapes\Described\Card;
use Tests\Fixtures\WireShapes\Described\Shelf;
use Tests\Fixtures\WireShapes\Joined\Framed;
use Tests\Fixtures\WireShapes\Undescribed\Loose;

/** What the spec's generator is told that a class of fixtures or of the app sends. */
function describedTo(string $class, string $method = 'jsonSerialize'): ?Type
{
    return (new DescribedWireShape)->getMethodReturnType(
        new MethodCallEvent(new ObjectType($class), $method, new GlobalScope, new UnresolvableArgumentTypeBag([]), null),
    );
}

test('the spec takes a class for what it says it sends', function () {
    // The alias is spelled out, an enum stands as itself, an optional field
    // stays optional, a map that goes out bare when empty is the map, and
    // `internal`, which Card keeps home, is not there.
    expect(describedTo(Card::class)?->toString())->toBe('array{title: string, year: int|null, tags: array<string>, tone: Tests\Fixtures\WireShapes\Described\Tone, grade: Tests\Fixtures\WireShapes\Described\Grade, badge: Tests\Fixtures\WireShapes\Described\Badge|null, bag: array{note?: string, mood?: Tests\Fixtures\WireShapes\Described\Kinds\Mood, ...<string, mixed>}, counts: array<string, int>, flagged?: boolean, nested: array{anything: mixed}}');
});

test('an alias imported under another name reads the same', function () {
    expect(describedTo(Shelf::class)?->toString())->toBe('array{cards: array<Tests\Fixtures\WireShapes\Described\Card>, bag: array{note?: string, mood?: Tests\Fixtures\WireShapes\Described\Kinds\Mood, ...<string, mixed>}, pocket: array{note?: string, mood?: Tests\Fixtures\WireShapes\Described\Kinds\Mood, ...<string, mixed>}}');
});

test('a shape that adds to another reads as one, with the fields of both', function () {
    expect(describedTo(Framed::class)?->toString())
        ->toBe('array{note?: string, mood?: Tests\Fixtures\WireShapes\Described\Kinds\Mood, frame: string, ...<string, mixed>}');
});

test('a description that names no class stops the export', function () {
    expect(fn () => describedTo(Framed::class, 'lost'))->toThrow(
        LogicException::class,
        'Tests\Fixtures\WireShapes\Joined\Framed describes its wire form with [Nowhere], which is no class.',
    );
});

test('a description that says no more than an array is left to the generator', function () {
    expect(describedTo(Loose::class))->toBeNull()
        ->and(describedTo(Card::class, 'missing'))->toBeNull();
});

test('only what the app sends is read from its description', function () {
    $extension = new DescribedWireShape;

    expect($extension->shouldHandle(new ObjectType(UserResource::class)))->toBeTrue()
        ->and($extension->shouldHandle(new ObjectType(UserMediaState::class)))->toBeTrue()
        ->and($extension->shouldHandle(new ObjectType(MediaRef::class)))->toBeFalse()
        ->and($extension->shouldHandle(new ObjectType(Collection::class)))->toBeFalse();
});
