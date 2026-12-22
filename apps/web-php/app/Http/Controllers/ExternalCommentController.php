<?php

namespace App\Http\Controllers;

use App\Contracts\ModerationClientInterface;
use App\Models\ApiClient;
use App\Models\Comment;
use App\Models\Stream;
use App\Services\ChatPushService;
use App\Services\CommentModerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExternalCommentController extends Controller
{
    public function store(
        Request $request,
        ModerationClientInterface $moderationClient,
        CommentModerationService $commentModeration,
        ChatPushService $chatPush,
    ): JsonResponse {
        $rawApiKey = $request->header('X-API-Key');
        if (! is_string($rawApiKey) || $rawApiKey === '') {
            return response()->json(['message' => 'Thông tin xác thực không hợp lệ.'], 401);
        }

        $apiClient = ApiClient::query()
            ->where('key_hash', hash('sha256', $rawApiKey))
            ->where('is_active', true)
            ->first();

        if (! $apiClient) {
            return response()->json(['message' => 'Thông tin xác thực không hợp lệ.'], 401);
        }

        $validated = $request->validate([
            'stream_id' => ['required', 'integer', 'exists:streams,id'],
            'author_name' => ['required', 'string', 'max:255', 'regex:/\S/u'],
            'body' => ['required', 'string', 'max:2000', 'regex:/\S/u'],
        ]);
        $idempotencyKey = $request->header('Idempotency-Key');

        if (! is_string($idempotencyKey) || trim($idempotencyKey) === '' || mb_strlen($idempotencyKey) > 255) {
            return response()->json(['message' => 'Cần cung cấp Idempotency-Key hợp lệ.'], 422);
        }

        $stream = Stream::findOrFail($validated['stream_id']);
        $body = trim($validated['body']);
        $authorName = trim($validated['author_name']);
        $comment = Comment::firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'stream_id' => $stream->id,
                'external_author_name' => $authorName,
                'body' => $body,
                'status' => 'pending_review',
                'moderation_source' => 'fallback_pending',
            ],
        );

        if (
            $comment->stream_id !== $stream->id
            || $comment->user_id !== null
            || $comment->external_author_name !== $authorName
            || $comment->body !== $body
        ) {
            return response()->json([
                'message' => 'Idempotency-Key đã được sử dụng cho một yêu cầu khác.',
            ], 409);
        }

        $created = $comment->wasRecentlyCreated;
        if ($created) {
            $commentModeration->moderate($comment, $stream, null, $moderationClient);
            $chatPush->publishCommentCreated($stream, $comment->fresh());
        }

        $comment->refresh();

        return response()->json([
            'comment' => [
                'id' => $comment->id,
                'stream_id' => $comment->stream_id,
                'author_name' => $comment->external_author_name,
                'body' => $comment->body,
                'status' => $comment->status,
                'created_at' => $comment->created_at?->toIso8601String(),
            ],
            'duplicate' => ! $created,
        ], $created ? 201 : 200);
    }
}
