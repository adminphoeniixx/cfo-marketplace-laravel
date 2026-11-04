<?php

namespace App\Http\Controllers;

use App\Models\Faq;
use App\Models\LegalPage;
use App\Models\Setting;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "How do I reach you?", on a URL rather than inside the app.
 *
 * App Store Connect asks for a Support URL and rejects one that does not lead
 * to a way of contacting the developer. The app already has all of this over
 * `GET /api/customer/support/config`; this is the same settings and the same
 * FAQ, for somebody holding a browser instead of a token.
 */
class SupportPageController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('Support', [
            'store' => [
                'name' => Setting::cached('store_name', config('app.name')),
                'email' => Setting::cached('store_email') ?: null,
                'phone' => Setting::cached('store_phone') ?: null,
                'hours' => Setting::cached('support_hours') ?: null,
            ],
            'faq' => Faq::live()
                ->orderBy('position')
                ->orderBy('id')
                ->get(['id', 'question', 'answer'])
                ->map(fn (Faq $faq) => $faq->only(['id', 'question', 'answer']))
                ->all(),
            'legal' => LegalPage::readable()
                ->orderBy('title')
                ->get(['slug', 'title'])
                ->map(fn (LegalPage $page) => $page->only(['slug', 'title']))
                ->all(),
        ]);
    }
}
