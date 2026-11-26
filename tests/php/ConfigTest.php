<?php

declare(strict_types=1);

namespace Phpad\Tests;

use Phpad\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     */
    private function config(array $extra = []): Config
    {
        return Config::fromArray(['access' => 'public', 'server_secret' => str_repeat('x', 32)] + $extra);
    }

    public function testCodeThemeDefaultsToDraculaAndCanBeChanged(): void
    {
        self::assertSame('dracula', $this->config()->codeTheme);
        self::assertSame('nord', $this->config(['code_theme' => 'nord'])->codeTheme);
    }

    public function testUnknownCodeThemeIsRejected(): void
    {
        $this->expectExceptionMessage('config: "code_theme" must be one of dracula, github');
        $this->config(['code_theme' => 'rainbow']);
    }
}
