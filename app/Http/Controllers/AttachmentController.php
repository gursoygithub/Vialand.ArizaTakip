<?php

namespace App\Http\Controllers;

use App\Models\Ticket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * An attachment on the request page. The right to see the request is asked
 * at every opening; the file's own address only works for a few minutes,
 * so a copied one is of no use later.
 */
class AttachmentController extends Controller
{
    public const MINUTES = 5;

    public function __invoke(Request $request, int $media): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->can('view_team::ticket'), 403);

        $file = Media::query()->where('model_type', (new Ticket)->getMorphClass())->findOrFail($media);
        abort_unless(Ticket::query()->visibleInTeamWorkflow($user)->whereKey($file->model_id)->exists(), 404);

        return redirect()->away($file->getTemporaryUrl(now()->addMinutes(self::MINUTES)))
            ->withHeaders(['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
    }
}
