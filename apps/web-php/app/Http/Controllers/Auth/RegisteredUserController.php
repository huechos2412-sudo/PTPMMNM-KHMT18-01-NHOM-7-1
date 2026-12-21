<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    public function create(): View
    {
        return view('auth.register');
    }

    public function store(Request $request): RedirectResponse|Response
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ]);

        try {
            $user = User::create([
                ...$validated,
                'role' => 'viewer',
            ]);
        } catch (QueryException $exception) {
            Log::error('User registration database insert failed.', [
                'operation' => 'register',
                'sql_state' => $exception->errorInfo[0] ?? (string) $exception->getCode(),
                'connection' => (new User)->getConnectionName() ?? config('database.default'),
            ]);

            return response('Không thể lưu tài khoản lúc này. Vui lòng thử lại sau.', 503);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('streams.index');
    }
}
