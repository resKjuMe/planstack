<?php

namespace Tests\Unit;

use App\Support\GitHubLogin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GitHubLoginTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function logins(): array
    {
        return [
            'mit Firmensuffix' => ['fredrik-alexander_clockodo', 'Fredrik Alexander'],
            'ohne Suffix' => ['jana-koehler', 'Jana Koehler'],
            'einzelnes Wort' => ['dependabot', 'Dependabot'],
        ];
    }

    #[DataProvider('logins')]
    public function test_display_name(string $login, string $expected): void
    {
        $this->assertSame($expected, GitHubLogin::displayName($login));
    }
}
