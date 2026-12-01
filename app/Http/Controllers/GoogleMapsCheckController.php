<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * The hidden page Pengaturan Sistem tests a Google Maps key in. Google limits a browser key to the
 * websites set in Google Cloud Console, so the key is tried from this panel's own address, in an iframe
 * so every test loads Google Maps fresh. The key itself arrives by postMessage, never in the URL.
 */
class GoogleMapsCheckController extends Controller
{
    public function __invoke(Request $request): View
    {
        abort_unless((bool) $request->user()?->can('View:PengaturanSistem'), 403);

        return view('google-maps-check');
    }
}
