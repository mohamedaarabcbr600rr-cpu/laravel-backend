<?php

namespace App\Http\Controllers;

use App\Models\PushToken;
use Illuminate\Http\Request;

class PushTokenController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255', 'regex:/^Expo(nent)?PushToken\[.+\]$/'],
            'platform' => 'nullable|string|max:20',
            'device_name' => 'nullable|string|max:255',
        ]);

        PushToken::updateOrCreate(
            ['token' => $data['token']],
            [
                'user_id' => $request->user()->id,
                'platform' => $data['platform'] ?? null,
                'device_name' => $data['device_name'] ?? null,
            ]
        );

        return response()->json(['status' => 'saved']);
    }

    public function destroy(Request $request)
    {
        $request->validate(['token' => 'required|string']);

        PushToken::where('user_id', $request->user()->id)
            ->where('token', $request->token)
            ->delete();

        return response()->json(['status' => 'deleted']);
    }
}