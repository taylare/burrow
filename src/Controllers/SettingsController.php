<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Core\Session;
use Burrow\Repositories\UserRepository;
use Burrow\Services\HtmlSanitiser;

/**
 * Display name and bio.
 */
final class SettingsController extends Controller
{
    private const MAX_BIO_LENGTH = 2000;

    public function show(): void
    {
        $user = $this->requireUser();

        $this->render('settings/show.twig', [
            'display_name' => $user['display_name'],
            'bio_text' => HtmlSanitiser::toEditableText($user['bio']),
        ]);
    }

    public function save(): void
    {
        $user = $this->requireUser();

        $displayName = mb_substr($this->input('display_name'), 0, 100);
        $bioHtml = (new HtmlSanitiser())->clean(mb_substr($this->input('bio'), 0, self::MAX_BIO_LENGTH));

        (new UserRepository($this->app->db()))->updateProfile(
            $user['id'],
            $displayName !== '' ? $displayName : $user['username'],
            $bioHtml ?? ''
        );

        Session::flash('success', 'Profile saved.');
        $this->redirect('/settings');
    }
}
