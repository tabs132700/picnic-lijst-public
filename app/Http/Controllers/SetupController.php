<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\Settings;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** First-time setup: PINs, the Picnic account, and opening the app elsewhere. */
class SetupController extends Controller
{
    public function show(Access $access): View
    {
        return view('setup', ['hasAdminPin' => $access->hasAdminPin(), 'hasWorkerPin' => $access->hasWorkerPin()]);
    }

    public function done(Settings $settings): Response
    {
        $settings->set('setup_done', '1');

        return response()->noContent();
    }
}
