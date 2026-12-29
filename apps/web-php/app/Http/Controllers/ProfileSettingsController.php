<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class ProfileSettingsController extends Controller
{
    public function edit(Request $request): View
    {
        $activeTab = $request->query('tab') === 'security' ? 'security' : 'profile';

        return view('profile.settings', [
            'user' => $request->user(),
            'activeTab' => $activeTab,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'bio' => ['nullable', 'string', 'max:1000'],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'banner' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_avatar' => ['sometimes', 'boolean'],
            'remove_banner' => ['sometimes', 'boolean'],
        ], [
            'bio.max' => 'Phần giới thiệu kênh không được vượt quá 1000 ký tự.',
            'avatar.image' => 'Ảnh đại diện phải là tệp hình ảnh hợp lệ.',
            'avatar.mimes' => 'Ảnh đại diện chỉ hỗ trợ định dạng JPG, JPEG, PNG hoặc WEBP.',
            'avatar.max' => 'Ảnh đại diện không được vượt quá 2 MB.',
            'banner.image' => 'Ảnh nền phải là tệp hình ảnh hợp lệ.',
            'banner.mimes' => 'Ảnh nền chỉ hỗ trợ định dạng JPG, JPEG, PNG hoặc WEBP.',
            'banner.max' => 'Ảnh nền không được vượt quá 5 MB.',
        ]);

        $updates = [];
        $disk = Storage::disk('public');

        if ($request->exists('bio')) {
            $trimmedBio = trim((string) ($validated['bio'] ?? ''));
            $updates['bio'] = $trimmedBio !== '' ? $trimmedBio : null;
        }

        if ($request->boolean('remove_avatar')) {
            if ($user->avatar_path && ! str_starts_with($user->avatar_path, 'http')) {
                $disk->delete($user->avatar_path);
            }
            $updates['avatar_path'] = null;
        }

        if ($request->hasFile('avatar')) {
            $newAvatarPath = $request->file('avatar')->store('avatars', 'public');
            if ($user->avatar_path && ! str_starts_with($user->avatar_path, 'http')) {
                $disk->delete($user->avatar_path);
            }
            $updates['avatar_path'] = $newAvatarPath;
        }

        if ($request->boolean('remove_banner')) {
            if ($user->banner_path && ! str_starts_with($user->banner_path, 'http')) {
                $disk->delete($user->banner_path);
            }
            $updates['banner_path'] = null;
        }

        if ($request->hasFile('banner')) {
            $newBannerPath = $request->file('banner')->store('banners', 'public');
            if ($user->banner_path && ! str_starts_with($user->banner_path, 'http')) {
                $disk->delete($user->banner_path);
            }
            $updates['banner_path'] = $newBannerPath;
        }

        if ($updates !== []) {
            $user->update($updates);
        }

        return redirect()
            ->route('channels.show', $user)
            ->with('status', 'Đã cập nhật hồ sơ kênh.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['required', 'string', 'min:10', 'confirmed'],
        ], [
            'current_password.required' => 'Vui lòng nhập mật khẩu hiện tại.',
            'current_password.current_password' => 'Mật khẩu hiện tại không đúng.',
            'password.required' => 'Vui lòng nhập mật khẩu mới.',
            'password.min' => 'Mật khẩu mới phải có ít nhất 10 ký tự.',
            'password.confirmed' => 'Xác nhận mật khẩu mới không khớp.',
        ]);

        if ($validator->fails()) {
            return redirect()
                ->route('profile.edit', ['tab' => 'security'])
                ->withErrors($validator);
        }

        $validated = $validator->validated();
        $request->user()->update([
            'password' => $validated['password'],
        ]);

        $request->session()->regenerate();

        return redirect()
            ->route('profile.edit', ['tab' => 'security'])
            ->with('status', 'Đã cập nhật mật khẩu tài khoản.');
    }
}
