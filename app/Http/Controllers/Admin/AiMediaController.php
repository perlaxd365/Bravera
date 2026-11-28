<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Modules\AiManager\Models\WaMessage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AiMediaController extends Controller
{
    public function __invoke(WaMessage $message): BinaryFileResponse
    {
        $media = is_array($message->media) ? $message->media : [];
        $path = $media['path'] ?? null;

        abort_unless(is_string($path) && is_file($path), 404);

        $real = realpath($path);
        $base = realpath(storage_path('app/ai-vouchers'));

        abort_unless($real !== false && $base !== false && str_starts_with($real, $base), 403);

        return response()->file($real, [
            'Content-Type' => $media['mime'] ?? 'application/octet-stream',
        ]);
    }
}
