<?php

namespace App\Http\Controllers;

use App\Models\EmancipationEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class InternshipRequestController extends Controller
{
    public function evidence(Request $request, EmancipationEvidence $evidence): BinaryFileResponse
    {
        Gate::authorize('view', $evidence);
        $media = $evidence->getFirstMedia('emancipation_evidence');
        abort_if($media === null || $media->disk !== 'local' || ! is_file($media->getPath()), 404);

        return response()->file($media->getPath(), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }
}
