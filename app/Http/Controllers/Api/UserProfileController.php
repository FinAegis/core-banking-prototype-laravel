<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\NoControlCharacters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

class UserProfileController extends Controller
{
    /**
     * Upload or replace user avatar.
     */
    #[OA\Post(
        path: '/api/v1/users/avatar',
        operationId: 'uploadAvatar',
        summary: 'Upload user avatar',
        tags: ['User'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(
            mediaType: 'multipart/form-data',
            schema: new OA\Schema(required: ['avatar'], properties: [
            new OA\Property(property: 'avatar', type: 'string', format: 'binary', description: 'Image file (jpg, png, webp, max 2MB)'),
            ])
        ))
    )]
    #[OA\Response(response: 200, description: 'Avatar uploaded')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 422, description: 'Validation error')]
    public function uploadAvatar(Request $request): JsonResponse
    {
        $request->validate([
            'avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=4096,max_height=4096'],
        ]);

        /** @var User $user */
        $user = $request->user();

        // Delete old avatar if exists
        if ($user->avatar && Storage::disk('public')->exists($user->avatar)) {
            Storage::disk('public')->delete($user->avatar);
        }

        /** @var \Illuminate\Http\UploadedFile $file */
        $file = $request->file('avatar');
        $path = $file->store('avatars', 'public');

        if ($path === false) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'UPLOAD_FAILED', 'message' => 'Failed to store avatar.'],
            ], 500);
        }

        $user->update(['avatar' => $path]);

        return response()->json([
            'success' => true,
            'data'    => [
                'avatar_url' => Storage::disk('public')->url($path),
            ],
        ]);
    }

    /**
     * Remove user avatar.
     */
    #[OA\Delete(
        path: '/api/v1/users/avatar',
        operationId: 'deleteAvatar',
        summary: 'Remove user avatar',
        tags: ['User'],
        security: [['sanctum' => []]]
    )]
    #[OA\Response(response: 200, description: 'Avatar removed')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    public function deleteAvatar(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->avatar && Storage::disk('public')->exists($user->avatar)) {
            Storage::disk('public')->delete($user->avatar);
        }

        $user->update(['avatar' => null]);

        return response()->json([
            'success' => true,
            'data'    => ['message' => 'Avatar removed.'],
        ]);
    }

    /**
     * Change the name the app shows. Only the name changes.
     */
    #[OA\Patch(
        path: '/api/v1/users/profile',
        operationId: 'updateProfileName',
        summary: 'Change the user name',
        tags: ['User'],
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name'], properties: [
            new OA\Property(property: 'name', type: 'string', maxLength: 120, example: 'Jane Doe', description: 'Spaces at the ends are removed and repeated spaces become one'),
        ]))
    )]
    #[OA\Response(response: 200, description: 'Name changed')]
    #[OA\Response(response: 401, description: 'Unauthorized')]
    #[OA\Response(response: 422, description: 'Validation error')]
    public function updateProfile(Request $request): JsonResponse
    {
        $request->validate(['name' => ['required', 'string']]);

        $raw = $request->input('name');
        $name = is_string($raw) ? (string) preg_replace('/\h+/u', ' ', trim($raw)) : '';

        Validator::make(['name' => $name], [
            'name' => ['required', 'string', 'max:120', new NoControlCharacters()],
        ])->validate();

        /** @var User $user */
        $user = $request->user();
        $user->update(['name' => $name]);

        return response()->json([
            'success' => true,
            'data'    => ['name' => $user->name],
        ]);
    }
}
