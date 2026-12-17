<?php

namespace App\Http\Controllers;

use App\Models\ApiKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApiKeyController extends Controller
{
    private const MAX_KEYS = 5;

    public function index(): JsonResponse
    {
        return $this->keys();
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(
            ['name' => ['required', 'string', 'max:60']],
            ['name.*' => __('Typ voor welke app de sleutel is (maximaal 60 tekens).')],
        );

        if (ApiKey::count() >= self::MAX_KEYS) {
            return response()->json(['message' => __('Je hebt al :max sleutels. Verwijder er eerst een.', ['max' => self::MAX_KEYS])], 422);
        }

        return $this->keys(ApiKey::issue($data['name']));
    }

    public function destroy(int $key): JsonResponse
    {
        ApiKey::whereKey($key)->delete();

        return $this->keys();
    }

    private function keys(?string $newKey = null): JsonResponse
    {
        return response()->json([
            'keys' => ApiKey::oldest('id')->get(['id', 'name', 'created_at', 'last_used_at']),
            'new_key' => $newKey,
        ])->header('Cache-Control', 'no-store');
    }
}
