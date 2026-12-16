<?php

declare(strict_types=1);

namespace App\Controller;

use App\App\View;
use App\Http\Auth;
use App\Http\LoginResult;
use App\Http\Request;
use App\Http\Response;

final class AuthController
{
    public function __construct(private readonly View $view, private readonly Auth $auth)
    {
    }

    /** @param array<string,string> $params */
    public function showLogin(Request $request, array $params = []): Response
    {
        if ($this->auth->check()) {
            return Response::redirect('/');
        }

        return $this->loginPage(null);
    }

    /** @param array<string,string> $params */
    public function login(Request $request, array $params = []): Response
    {
        $result = $this->auth->attempt($request->postString('password') ?? '', $request->ip());

        return match ($result) {
            LoginResult::Success => Response::redirect('/'),
            LoginResult::Throttled => $this->loginPage(
                'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.',
                429,
            )->withHeader('Retry-After', (string) Auth::WINDOW_S),
            LoginResult::InvalidCredentials => $this->loginPage('Das Passwort ist nicht korrekt.'),
        };
    }

    /** @param array<string,string> $params */
    public function logout(Request $request, array $params = []): Response
    {
        $this->auth->logout();

        return Response::redirect('/login');
    }

    private function loginPage(?string $error, int $status = 200): Response
    {
        return Response::html($this->view->render('login', [
            'title' => 'Anmeldung',
            'error' => $error,
        ]), $status);
    }
}
