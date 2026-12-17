<?php

namespace App\Http\Controllers;

use App\Models\Note;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NoteController extends Controller
{
    private const MAX_NOTES = 100;

    public function index(): JsonResponse
    {
        return response()->json(['notes' => Note::latest('id')->get(['id', 'body', 'created_at'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(
            ['body' => ['required', 'string', 'max:500']],
            ['body.required' => __('Typ eerst een notitie.'), 'body.*' => __('Een notitie mag maximaal 500 tekens lang zijn.')],
        );

        if (Note::count() >= self::MAX_NOTES) {
            return response()->json(['message' => __('Er zijn al :max notities. Verwijder er eerst een.', ['max' => self::MAX_NOTES])], 422);
        }

        Note::create($data);

        return $this->index();
    }

    public function destroy(int $note): JsonResponse
    {
        Note::whereKey($note)->delete();

        return $this->index();
    }
}
