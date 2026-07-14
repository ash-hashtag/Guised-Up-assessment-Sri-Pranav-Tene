<?php

namespace App\Http\Controllers;

use App\Models\Interaction;
use Illuminate\Http\Request;

class InteractionController extends Controller
{
    /**
     * Log a user interaction (view, reply, reaction) against a post.
     */
    public function store(Request $request)
    {
        $request->validate([
            'post_id' => 'required|exists:posts,id',
            'type' => 'required|in:view,reply,reaction',
        ]);

        Interaction::create([
            'user_id' => $request->user()->id,
            'post_id' => $request->post_id,
            'type' => $request->type,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Interaction logged successfully.'
        ], 201);
    }
}
