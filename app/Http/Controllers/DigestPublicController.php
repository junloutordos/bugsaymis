<?php

namespace App\Http\Controllers;

use App\Mail\DigestMail;
use App\Models\Digest\DigestDelivery;
use App\Models\Digest\DigestSubscription;
use App\Models\Digest\DigestType;
use App\Models\User;
use App\Services\Digest\DigestComposer;
use App\Services\Digest\DigestUnsubscribeLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * No-login pages reached from the digest email. Every route here is behind the `signed` middleware.
 * Models are loaded by id inside the action (not by route-model binding) so the signature is checked
 * first: an unsigned request gets 403 whether or not the id exists, and cannot probe for valid ids.
 */
class DigestPublicController extends Controller
{
    public function show(Request $request, int $user, int $type): InertiaResponse
    {
        [$user, $type] = [User::findOrFail($user), DigestType::findOrFail($type)];

        return Inertia::render('Digest/Unsubscribe', [
            'typeName' => $type->name,
            'firstName' => Str::before(trim($user->nickname ?: $user->name), ' '),
            'subscribed' => $type->isSubscribed($user),
            'actionUrl' => $request->fullUrl(),
        ]);
    }

    /** Also the target of the one-click List-Unsubscribe-Post request, which sends no `action`. */
    public function store(Request $request, int $user, int $type): JsonResponse
    {
        [$user, $type] = [User::findOrFail($user), DigestType::findOrFail($type)];

        $action = $request->input('action', 'unsubscribe');
        abort_unless(in_array($action, ['unsubscribe', 'unsubscribe_all', 'resubscribe'], true), 422);

        $types = $action === 'unsubscribe_all' ? DigestType::all() : collect([$type]);
        foreach ($types as $t) {
            DigestSubscription::updateOrCreate(
                ['user_id' => $user->id, 'digest_type_id' => $t->id],
                ['enabled' => $action === 'resubscribe'],
            );
        }

        return response()->json(['subscribed' => $type->isSubscribed($user)]);
    }

    /** "View in browser": the same content the email carried, recomputed for that person. */
    public function view(int $delivery, DigestComposer $composer, DigestUnsubscribeLinks $links): Response
    {
        $delivery = DigestDelivery::findOrFail($delivery);
        $edition = $delivery->edition()->with('type')->firstOrFail();
        $user = $delivery->user()->firstOrFail();

        $content = $composer->compose($edition, $user);
        abort_if($content === null, 404);

        $mail = new DigestMail($user, $delivery, $content, $links->unsubscribeUrl($user, $edition->type), $links->browserUrl($delivery));

        return response($mail->render());
    }
}
