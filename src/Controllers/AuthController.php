<?php

declare(strict_types=1);

namespace Burrow\Controllers;

use Burrow\Core\Session;
use Burrow\Repositories\ShelfRepository;
use Burrow\Repositories\ThemeRepository;
use Burrow\Repositories\UserRepository;

/**
 * Sign up, log in and log out.
 */
final class AuthController extends Controller
{
    // Usernames become part of the profile page address, so keep them URL-safe
    private const USERNAME_PATTERN = '/^[a-z0-9_]{3,30}$/';

    // Words that would clash with our own pages or confuse people
    private const RESERVED_USERNAMES = ['admin', 'api', 'www', 'mail', 'support', 'burrow', 'help', 'settings', 'login'];

    public function showRegister(): void
    {
        $this->render('auth/register.twig', ['old' => [], 'errors' => []]);
    }

    public function register(): void
    {
        $users = new UserRepository($this->app->db());

        $username = strtolower($this->input('username'));
        $email = strtolower($this->input('email'));
        $displayName = $this->input('display_name');
        $password = $_POST['password'] ?? '';

        $errors = [];

        if (preg_match(self::USERNAME_PATTERN, $username) !== 1) {
            $errors['username'] = 'Use 3 to 30 lowercase letters, numbers or underscores.';
        } elseif (in_array($username, self::RESERVED_USERNAMES, true) || $users->usernameExists($username)) {
            $errors['username'] = 'That username is taken, sorry!';
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'That doesn\'t look like an email address.';
        } elseif ($users->emailExists($email)) {
            $errors['email'] = 'There\'s already an account with that email. Try logging in?';
        }

        if (!is_string($password) || mb_strlen($password) < 8) {
            $errors['password'] = 'Passwords need at least 8 characters.';
        }

        if ($errors !== []) {
            $this->render('auth/register.twig', [
                'errors' => $errors,
                'old' => ['username' => $username, 'email' => $email, 'display_name' => $displayName],
            ], 422);

            return;
        }

        $userId = $users->create($username, $email, $password, $displayName !== '' ? $displayName : $username);

        // Every new reader starts with a couple of shelves and the default theme
        (new ShelfRepository($this->app->db()))->createDefaults($userId);
        (new ThemeRepository($this->app->db()))->assignDefault($userId);

        $this->app->auth()->login($userId);
        Session::flash('success', 'Welcome to Burrow! Find a book to get started, or import your Goodreads library.');
        $this->redirect('/');
    }

    public function showLogin(): void
    {
        $this->render('auth/login.twig', ['next' => $this->query('next'), 'login' => '']);
    }

    public function login(): void
    {
        $login = strtolower($this->input('login'));
        $password = $_POST['password'] ?? '';
        $user = (new UserRepository($this->app->db()))->findForLogin($login);

        if ($user === null || !is_string($password) || !password_verify($password, $user['password_hash'])) {
            // Same message either way, so the form can't be used to find out
            // which usernames or emails exist
            Session::flash('error', 'That username or password didn\'t match.');
            $this->render('auth/login.twig', ['next' => $this->input('next'), 'login' => $login], 422);

            return;
        }

        $this->app->auth()->login($user['id']);

        // Only follow "next" if it's a path on this site, never a full URL
        $next = $this->input('next');
        $this->redirect(str_starts_with($next, '/') && !str_starts_with($next, '//') ? $next : '/');
    }

    public function logout(): void
    {
        $this->app->auth()->logout();
        $this->redirect('/');
    }
}
