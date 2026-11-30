<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Db;
use Phpad\Styles;
use PHPUnit\Framework\TestCase;

final class StylesTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private Styles $styles;

    protected function setUp(): void
    {
        $this->styles = new Styles(Db::open(':memory:', __DIR__ . '/../../app/migrations'));
    }

    public function testWithoutFrontMatterAllIsCss(): void
    {
        self::assertSame(['title' => '', 'css' => ":root { --accent: red; }\n"], Styles::parse(":root { --accent: red; }\n"));
        self::assertSame(['title' => '', 'css' => ''], Styles::parse(''));
        self::assertSame('', Styles::parse("/* --- */\n---\n")['title'], 'only at the very start');
    }

    public function testTheFrontMatterGivesTheTitle(): void
    {
        self::assertSame(['title' => 'Team notes', 'css' => "body {}\n"], Styles::parse("---\ntitle: Team notes\n---\nbody {}\n"));
        self::assertSame('Team: "notes"', Styles::parse("---\n# a comment\n\ntitle:   Team: \"notes\"  \n---\n")['title']);
        self::assertSame('Quoted', Styles::parse("---\ntitle: 'Quoted'\n---\n")['title']);
        self::assertSame('Quoted', Styles::parse("---\ntitle: \"Quoted\"\n---")['title'], 'closing line at the very end');
        self::assertSame(['title' => 'Windows', 'css' => "a {}\n"], Styles::parse("---\r\ntitle: Windows\r\n---\r\na {}\r\n"));
        self::assertSame(['title' => '', 'css' => 'a {}'], Styles::parse("---\n---\na {}"), 'empty front matter');
        self::assertSame('Ünïcödé ✓', Styles::parse("---\ntitle: Ünïcödé ✓\n---\n")['title']);
    }

    public function testMistakesAreExplained(): void
    {
        foreach (
            [
                "---\ntitle: x\n" => 'no closing --- line',
                "---\ncolor: red\n---\n" => 'line 2: unknown setting "color" (only title is supported)',
                "---\n\njust text\n---\n" => 'line 3: expected "key: value"',
                "---\ntitle: " . str_repeat('x', 101) . "\n---\n" => 'at most 100 characters',
                "---\ntitle: a\tb\n---\n" => 'one line',
                str_repeat('a', Styles::MAX_BYTES + 1) => 'larger than 64 KB',
                "body { content: '\xff'; }" => 'not valid UTF-8',
                "body {}\0" => 'not valid UTF-8',
            ] as $source => $message
        ) {
            try {
                Styles::parse($source);
                self::fail('accepted ' . var_export($source, true));
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testPublishingMakesItCurrent(): void
    {
        self::assertNull($this->styles->current());
        self::assertNull($this->styles->latest());
        self::assertSame([], $this->styles->versions());

        $first = $this->styles->publish("---\ntitle: One\n---\nbody { color: red; }\n", self::NOW);
        self::assertSame(['hash' => Styles::hash("---\ntitle: One\n---\nbody { color: red; }\n"), 'title' => 'One'], $first);
        self::assertMatchesRegularExpression(Styles::HASH_PATTERN, $first['hash']);
        $second = $this->styles->publish('body { color: blue; }', self::NOW + 60);

        self::assertSame(['hash' => $second['hash'], 'title' => ''], $this->styles->current());
        self::assertSame(['source' => 'body { color: blue; }', 'hash' => $second['hash']], $this->styles->latest());
        $versions = $this->styles->versions();
        self::assertSame([$second['hash'], $first['hash']], array_column($versions, 'hash'), 'newest first');
        self::assertSame([self::NOW + 60, self::NOW], array_column($versions, 'created_at'));
        self::assertSame(['', 'One'], array_column($versions, 'title'));
        self::assertSame("---\ntitle: One\n---\nbody { color: red; }\n", $this->styles->source($versions[1]['id']));
        self::assertNull($this->styles->source(999));
    }

    public function testTheCssOfEveryKeptVersionIsServedWithoutFrontMatter(): void
    {
        $old = $this->styles->publish("---\ntitle: Old\n---\nbody { color: red; }\n", self::NOW);
        $this->styles->publish('body { color: blue; }', self::NOW);
        self::assertSame("body { color: red; }\n", $this->styles->css($old['hash']), 'tabs that did not switch yet still get theirs');
        self::assertNull($this->styles->css('0123456789abcdef'));
        self::assertNull($this->styles->css('../../etc/passwd'));
    }

    public function testRepublishingTheSameSourceIsANewVersion(): void
    {
        $a = $this->styles->publish('a {}', self::NOW);
        $this->styles->publish('b {}', self::NOW);
        $again = $this->styles->publish('a {}', self::NOW);
        self::assertSame($a, $again);
        self::assertCount(3, $this->styles->versions());
        self::assertSame('a {}', $this->styles->css($a['hash']));
    }

    public function testAnInvalidSourceIsNotPublished(): void
    {
        $this->styles->publish('a {}', self::NOW);
        try {
            $this->styles->publish("---\nfont: x\n---\n", self::NOW);
            self::fail('published');
        } catch (\InvalidArgumentException) {
        }
        self::assertCount(1, $this->styles->versions());
        self::assertSame('a {}', $this->styles->latest()['source'] ?? null);
    }

    public function testOnlyTheNewestVersionsAreKept(): void
    {
        for ($i = 1; $i <= Styles::KEEP + 2; $i++) {
            $this->styles->publish("/* $i */", self::NOW + $i);
        }
        $versions = $this->styles->versions();
        self::assertCount(Styles::KEEP, $versions);
        self::assertSame('/* ' . (Styles::KEEP + 2) . ' */', $this->styles->source($versions[0]['id']));
        self::assertSame('/* 3 */', $this->styles->source($versions[Styles::KEEP - 1]['id']), 'the two oldest dropped out');
        self::assertNull($this->styles->css(Styles::hash('/* 1 */')));
    }

    public function testTheTemplateChangesNothingYet(): void
    {
        ['title' => $title, 'css' => $css] = Styles::parse(Styles::template());
        self::assertSame('', $title, 'the title line is commented out');
        $withoutComments = (string) preg_replace('~/\*.*?\*/~s', '', $css);
        self::assertDoesNotMatchRegularExpression('/--[a-z]/', $withoutComments, 'every variable is commented out');
    }

    /**
     * The variables are the stable interface for site styles: renaming one in style.css would silently
     * break every site style that sets it.
     */
    public function testEveryVariableOfTheTemplateExistsInPhpadsStylesheet(): void
    {
        preg_match_all('/(--[a-z0-9-]+):/', Styles::template(), $m);
        $names = array_unique($m[1]);
        self::assertGreaterThan(30, count($names));
        $stylesheet = (string) file_get_contents(__DIR__ . '/../../frontend/src/style.css');
        foreach ($names as $name) {
            self::assertStringContainsString("$name:", $stylesheet, "$name is in the template but not in style.css");
        }
    }
}
