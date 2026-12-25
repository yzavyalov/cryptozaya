<?php

namespace Tests\Feature;

use App\Http\Controllers\ColdWalletGuideController;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ColdWalletGuideTest extends TestCase
{
    public function test_guide_and_recovery_download_use_cabinet_middleware(): void
    {
        foreach (['cold-wallet.guide', 'cold-wallet.guide.download'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route);
            $this->assertContains('cabinet', $route->gatherMiddleware());
            $this->assertContains('GET', $route->methods());
        }

        $this->assertStringEndsWith('/cold-wallet-guide/ru', route('cold-wallet.guide', ['language' => 'ru']));
        $this->assertStringEndsWith('/cold-wallet-guide/recovery-download', route('cold-wallet.guide.download'));
    }

    public function test_both_languages_render_the_guide_view_and_report_recovery_availability(): void
    {
        $controller = app(ColdWalletGuideController::class);
        $path = base_path('dist/cold-wallet/zaya-wallet-recovery.html');
        $checksum = is_file($path) && is_readable($path) ? hash_file('sha256', $path) : false;

        foreach (['en', 'ru'] as $language) {
            $view = $controller->show($language);
            $this->assertSame('cabinet.cold-wallet.guide', $view->name());
            $data = $view->getData();
            $this->assertSame($language, $data['language']);
            $this->assertSame(is_string($checksum), $data['recoveryReady']);
            $this->assertSame(is_string($checksum) ? $checksum : null, $data['recoveryChecksum']);
        }
    }

    public function test_recovery_is_delivered_as_attachment_when_built(): void
    {
        $path = base_path('dist/cold-wallet/zaya-wallet-recovery.html');
        if (!is_file($path) || !is_readable($path)) {
            $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
            app(ColdWalletGuideController::class)->download();
            return;
        }

        $response = app(ColdWalletGuideController::class)->download();

        $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('zaya-wallet-recovery.html', $response->headers->get('Content-Disposition'));
        $this->assertSame(realpath($path), $response->getFile()->getRealPath());
    }
}
