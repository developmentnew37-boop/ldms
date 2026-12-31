<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ErrorPageTest extends TestCase
{
    public function test_unknown_path_renders_themed_404(): void
    {
        $this->get('/does-not-exist-ldms-error-page')
            ->assertNotFound()
            ->assertSeeText('Page not found')
            ->assertSeeText('404')
            ->assertSeeText('That URL is not in this desk')
            ->assertSeeText('Home');
    }

    #[DataProvider('errorViewProvider')]
    public function test_error_views_render_branded_shell(string $view, string $code, string $title): void
    {
        $html = view($view, [
            'exception' => new HttpException((int) $code),
        ])->render();

        $this->assertStringContainsString($code, $html);
        $this->assertStringContainsString($title, $html);
        $this->assertStringContainsString('LDMS', $html);
        $this->assertStringContainsString('--color-logo: #ff4a17', $html);
        $this->assertStringContainsString(route('home'), $html);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function errorViewProvider(): array
    {
        return [
            '401' => ['errors.401', '401', 'Sign in required'],
            '403' => ['errors.403', '403', 'Access denied'],
            '404' => ['errors.404', '404', 'Page not found'],
            '419' => ['errors.419', '419', 'Session expired'],
            '429' => ['errors.429', '429', 'Too many requests'],
            '500' => ['errors.500', '500', 'Something went wrong'],
            '503' => ['errors.503', '503', 'Back soon'],
        ];
    }
}
