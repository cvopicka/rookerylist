<?php
declare(strict_types=1);

namespace Rookery\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rookery\Lists\Similar;

/** "Find similar items": which titles are suggested as look-alikes, and how sure we are. */
final class SimilarTest extends TestCase
{
    /**
     * @param list<string|array{0: string, 1: bool}> $titles  [title, open] or just a title (completed)
     * @return array<string, list<array{0: string, 1: bool, 2: ?string}>> keep title => [title, likely, why]
     */
    private static function find(array $titles, array $notSame = []): array
    {
        $items = [];
        foreach ($titles as $i => $t) {
            [$title, $open] = is_array($t) ? $t : [$t, false];
            $items[] = ['id' => $i + 1, 'title' => $title, 'open' => $open, 'at' => sprintf('2026-01-%02d 10:00:00', $i + 1)];
        }
        $byId = array_column($items, 'title', 'id');
        $out = [];
        foreach (Similar::groups($items, $notSame) as $g) {
            $out[$byId[$g['keep']]] = array_map(fn ($m) => [$byId[$m['id']], $m['likely'], $m['why']], $g['items']);
        }
        return $out;
    }

    private static function pairs(string ...$t): array
    {
        return [Similar::pairKey($t[0], $t[1]) => true];
    }

    public function testKibbleFamilyIsOneGroupWithPuppyKibbleAsMaybe(): void
    {
        $g = self::find(['Kibble', ['Kibbles', true], 'Puppy Kibble', 'Carrots']);
        $this->assertSame(['Kibbles' => [
            ['Kibbles', true, null],       // kept: the open one
            ['Kibble', true, 'plural'],
            ['Puppy Kibble', false, 'inside'], // only a maybe: not ticked
        ]], $g);
    }

    public function testKeptItemComesFromTheSureMatchesEvenIfAMaybeIsNewer(): void
    {
        $g = self::find(['Kibble', ['Kibbles', true], ['Puppy Kibble', true]]);
        $this->assertSame(['Kibbles'], array_keys($g));
        $this->assertSame([['Kibbles', true, null], ['Kibble', true, 'plural'], ['Puppy Kibble', false, 'inside']], $g['Kibbles']);
    }

    public function testPluralsSpellingAndSpacing(): void
    {
        $this->assertArrayHasKey('Berry', self::find(['Berries', ['Berry', true]]));
        $this->assertArrayHasKey('Boxes', self::find(['Box', 'Boxes']));
        $this->assertArrayHasKey('Tomatoes', self::find(['Tomato', 'Tomatoes']));
        $this->assertArrayHasKey('Cookie', self::find(['Cookies', 'Cookie']));
        $this->assertSame(['Bananna', false, 'spelling'], self::find(['Bananna', 'Banana'])['Banana'][1]); // a maybe
        $this->assertSame('spelling', self::find(['Paper towls', 'Paper towels'])['Paper towels'][1][2]);
        $this->assertSame([['Paper towels', true, null], ['Papertowels', true, 'same']], self::find(['Paper towels', 'Papertowels'])['Paper towels']);
        $this->assertSame([['Paper towels', true, null], ['Papertowels', true, 'same']], self::find(['Papertowels', 'Paper towels'])['Paper towels']);
        $this->assertSame('spelling', self::find(['Toilet paper', 'Toliet paper'])['Toliet paper'][1][2]);
        $this->assertSame(['Milk'], array_keys(self::find(['Milk', 'Oat milk', 'Almond milk'])));
        $this->assertSame(['Kibble'], array_keys(self::find([['Puppy Kibble', true], ['Kibble', true]])));
        $this->assertSame('same', self::find(['Crème brûlée', 'creme brulee!'])['creme brulee!'][1][2]);
    }

    public function testThingsThatAreNotTheSame(): void
    {
        $this->assertSame([], self::find(['Cat food', 'Car food']));           // short word: not a typo
        $this->assertSame([], self::find(['Size 4 diapers', 'Size 5 diapers'])); // numbers differ
        $this->assertSame([], self::find(['2% milk', '1% milk']));
        $this->assertSame([], self::find(['Gas', 'Gap']));
        $this->assertSame([], self::find(['Grass', 'Glass']));
        $this->assertFalse(self::find(['Butter', 'Batter'])['Batter'][1][1] ?? false); // a maybe at most
        $this->assertSame([], self::find(['🥕', '🥕🥕']));                       // nothing to compare
        $this->assertSame([], self::find(['Bread', 'Milk', 'Eggs']));
    }

    public function testVeryCommonShortTitleIsNotSuggestedInsideEverything(): void
    {
        $g = self::find(['Milk', 'Almond milk', 'Oat milk', 'Soy milk', 'Goat milk', 'Coconut milk', 'Milk chocolate']);
        $this->assertSame([], $g);
        $this->assertCount(1, self::find(['Milk', 'Almond milk']));
    }

    public function testNotTheSameIsRememberedByTitle(): void
    {
        $g = self::find(['Kibble', ['Kibbles', true], 'Puppy Kibble'], self::pairs('Puppy kibble', 'KIBBLES'));
        // Puppy Kibble still links through "Kibble" (its own pair was not ruled out)…
        $this->assertCount(3, $g['Kibbles']);
        $all = self::pairs('Puppy Kibble', 'Kibbles') + self::pairs('Puppy Kibble', 'Kibble');
        $this->assertSame(['Kibbles' => [['Kibbles', true, null], ['Kibble', true, 'plural']]],
            self::find(['Kibble', ['Kibbles', true], 'Puppy Kibble'], $all));
        $this->assertSame(Similar::pairKey('A b', 'c'), Similar::pairKey('C', 'a-B'));
    }

    public function testLookAlikeWhenAdding(): void
    {
        $list = [['id' => 1, 'title' => 'Kibble', 'open' => false], ['id' => 2, 'title' => 'Milk', 'open' => true],
            ['id' => 3, 'title' => 'Paper towels', 'open' => true], ['id' => 4, 'title' => 'Cereal', 'open' => false]];
        $this->assertSame(1, Similar::lookAlike('Kibbles', $list));
        $this->assertSame(3, Similar::lookAlike('Papertowels', $list));
        $this->assertSame(4, Similar::lookAlike('Ceral', $list));
        $this->assertNull(Similar::lookAlike('Oat milk', $list));     // one name inside another is normal when adding
        $this->assertNull(Similar::lookAlike('Puppy Kibble', $list));
        $this->assertNull(Similar::lookAlike('Bread', $list));
        $this->assertNull(Similar::lookAlike('Kibbles', $list, [Similar::pairKey('kibble', 'KIBBLES') => true])); // said different
        // An open look-alike beats a completed one.
        $this->assertSame(6, Similar::lookAlike('Egg', [['id' => 5, 'title' => 'Eggs', 'open' => false], ['id' => 6, 'title' => 'eggs!', 'open' => true]]));
    }

    public function testBigListStaysQuick(): void
    {
        $titles = [];
        for ($i = 0; $i < 5000; $i++) {
            $titles[] = 'Item ' . base_convert((string) ($i * 7919), 10, 36) . ' thing';
        }
        $t = microtime(true);
        self::find($titles);
        $this->assertLessThan(5.0, microtime(true) - $t);
    }
}
