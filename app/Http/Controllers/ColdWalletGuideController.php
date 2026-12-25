<?php

namespace App\Http\Controllers;

use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ColdWalletGuideController extends Controller
{
    private function recoveryPath(): string
    {
        return base_path('dist/cold-wallet/zaya-wallet-recovery.html');
    }

    public function show(string $language = 'en'): View
    {
        abort_unless(in_array($language, ['en', 'ru'], true), 404);

        $path = $this->recoveryPath();
        $checksum = is_file($path) && is_readable($path)
            ? hash_file('sha256', $path)
            : false;

        return view('cabinet.cold-wallet.guide', [
            'language' => $language,
            'recoveryReady' => is_string($checksum),
            'recoveryChecksum' => is_string($checksum) ? $checksum : null,
        ]);
    }

    public function download(): BinaryFileResponse
    {
        $path = $this->recoveryPath();
        abort_unless(is_file($path) && is_readable($path), 404);

        // Deliver the existing offline recovery tool as an attachment, not an
        // executable page on the authenticated application's origin.
        return response()->download($path, 'zaya-wallet-recovery.html', [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
