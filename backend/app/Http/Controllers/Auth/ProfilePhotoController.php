<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\File\WebImage;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ProfilePhotoController extends Controller
{
    public function show(Request $request, WebImage $images): Response
    {
        $photo = $this->photoFor($request)->value('webp_base64');

        if ($photo === null) {
            return response()->noContent(204, ['Cache-Control' => 'private, no-store']);
        }

        $image = base64_decode($photo, true);
        abort_if($image === false, 500, __('gallery.storage_error'));
        if ($request->query('variant') === 'thumbnail') {
            $image = $images->thumbnail($image, 96);
        }

        return $this->imageResponse($image);
    }

    public function store(Request $request, WebImage $images): Response
    {
        $data = $request->validate([
            'image' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
        ]);
        $image = $images->encode($data['image'], 512);

        DB::table('profile_photos')->upsert([
            'user_id' => $request->user('api')->id,
            'webp_base64' => base64_encode($image),
        ], ['user_id'], ['webp_base64']);

        return $this->imageResponse($image);
    }

    public function destroy(Request $request): Response
    {
        $this->photoFor($request)->delete();

        return response()->noContent();
    }

    private function photoFor(Request $request): Builder
    {
        return DB::table('profile_photos')->where('user_id', $request->user('api')->id);
    }

    private function imageResponse(string $image): Response
    {
        return response($image, 200, [
            'Content-Type' => 'image/webp',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
