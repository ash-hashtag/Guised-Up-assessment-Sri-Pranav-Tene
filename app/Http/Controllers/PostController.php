<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\Interaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class PostController extends Controller
{
    /**
     * Create a new post, generate its vector embedding, and store it.
     */
    public function store(Request $request)
    {
        $request->validate([
            'text' => 'required|string',
            'image_url' => 'nullable|url',
        ]);

        $text = $request->text;
        $imageUrl = $request->image_url;

        // Calculate authenticity score based on marketing keyword penalties
        $authenticityScore = $this->calculateAuthenticityScore($text);

        // Fetch embedding from Python ML Service
        $embedding = null;
        try {
            $pythonUrl = env('PYTHON_ML_URL', 'http://python-ml:8001') . '/embed';
            $response = Http::timeout(5)->post($pythonUrl, ['text' => $text]);

            if ($response->successful()) {
                $embedding = $response->json('embedding');
            } else {
                logger()->warning('Python ML Service returned status ' . $response->status());
            }
        } catch (\Exception $e) {
            logger()->warning('Failed to connect to Python ML Service: ' . $e->getMessage());
        }

        // Fallback to deterministic local PHP embedding if Python service is unavailable
        if (is_null($embedding)) {
            logger()->info('Using local PHP deterministic fallback embedding.');
            $embedding = $this->generateFallbackEmbedding($text);
        }

        // Save post
        $post = Post::create([
            'user_id' => $request->user()->id,
            'text' => $text,
            'image_url' => $imageUrl,
            'authenticity_score' => $authenticityScore,
            'embedding' => $embedding,
        ]);

        // Automatically log a 'view' interaction for the author themselves
        Interaction::create([
            'user_id' => $request->user()->id,
            'post_id' => $post->id,
            'type' => 'view',
        ]);

        return response()->json($post, 201);
    }

    /**
     * Return a personalized feed for the authenticated user, ranked and paginated.
     */
    public function feed(Request $request)
    {
        $userId = $request->user()->id;

        // 1. Calculate user's positive interactions average embedding
        $averageVector = $this->getUserInterestVector($userId);
        $hasInterest = !is_null($averageVector);
        $embeddingString = $hasInterest ? ('[' . implode(',', $averageVector) . ']') : null;

        // 2. Query posts with the ranking formula:
        // Score = (3 * Authenticity + 4 * RelationshipDepth + 3 * SemanticSimilarity) * e^(-0.01 * AgeInHours)
        $posts = Post::select('posts.*')
            ->join('users', 'posts.user_id', '=', 'users.id')
            ->selectRaw('users.name as username')
            // Left join subquery for relationship depth points in the last 30 days
            ->leftJoinSub(
                DB::table('interactions')
                    ->join('posts', 'interactions.post_id', '=', 'posts.id')
                    ->select('posts.user_id as author_id')
                    ->selectRaw('LN(1 + SUM(CASE WHEN interactions.type = \'reaction\' THEN 5 WHEN interactions.type = \'reply\' THEN 3 ELSE 1 END)) as rel_score')
                    ->where('interactions.user_id', $userId)
                    ->where('interactions.created_at', '>=', Carbon::now()->subDays(30))
                    ->groupBy('posts.user_id'),
                'rel',
                'rel.author_id',
                '=',
                'posts.user_id'
            );

        if ($hasInterest) {
            $posts->selectRaw('(1 - (posts.embedding <=> ?::vector)) as similarity', [$embeddingString]);
        } else {
            $posts->selectRaw('0.5 as similarity');
        }

        // Add final score select:
        // Postgres EXTRACT(EPOCH FROM (NOW() - created_at)) / 3600 gives the age in hours
        $posts->selectRaw('
            (3.0 * posts.authenticity_score + 4.0 * COALESCE(rel.rel_score, 0) + 3.0 * ' . ($hasInterest ? '(1 - (posts.embedding <=> ?::vector))' : '0.5') . ') 
            * EXP(-0.01 * (EXTRACT(EPOCH FROM (CURRENT_TIMESTAMP - posts.created_at)) / 3600)) as score
        ', $hasInterest ? [$embeddingString] : []);

        // Sort descending by score
        $posts->orderByRaw('score DESC');

        // Paginate 20 results per page
        $paginated = $posts->paginate(20);

        // Map data to display fields nicely
        $paginated->getCollection()->transform(function ($post) use ($userId) {
            // Check if current user has reacted to this post
            $hasReacted = Interaction::where('user_id', $userId)
                ->where('post_id', $post->id)
                ->where('type', 'reaction')
                ->exists();

            return [
                'id' => $post->id,
                'username' => $post->username,
                'avatar_url' => null, // Placeholder as requested
                'text' => $post->text,
                'image_url' => $post->image_url,
                'authenticity_score' => (float) $post->authenticity_score,
                'score' => (float) ($post->score ?? 0.0),
                'time_ago' => $post->created_at->diffForHumans(),
                'has_reacted' => $hasReacted,
                'created_at' => $post->created_at,
            ];
        });

        return response()->json([
            'data' => $paginated->items(),
            'links' => [
                'first' => $paginated->url(1),
                'last' => $paginated->url($paginated->lastPage()),
                'prev' => $paginated->previousPageUrl(),
                'next' => $paginated->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'last_page' => $paginated->lastPage(),
                'total' => $paginated->total(),
            ]
        ]);
    }


    /**
     * Natural language search across posts using vector similarity.
     */
    public function search(Request $request)
    {
        $request->validate([
            'q' => 'required|string',
        ]);

        $query = $request->q;

        // Fetch embedding from Python ML Service
        $embedding = null;
        try {
            $pythonUrl = env('PYTHON_ML_URL', 'http://python-ml:8001') . '/embed';
            $response = Http::timeout(5)->post($pythonUrl, ['text' => $query]);

            if ($response->successful()) {
                $embedding = $response->json('embedding');
            }
        } catch (\Exception $e) {
            logger()->warning('Failed to connect to Python ML Service for search: ' . $e->getMessage());
        }

        // Fallback to deterministic local PHP embedding
        if (is_null($embedding)) {
            $embedding = $this->generateFallbackEmbedding($query);
        }

        $embeddingString = '[' . implode(',', $embedding) . ']';

        $posts = Post::select('posts.*')
            ->join('users', 'posts.user_id', '=', 'users.id')
            ->selectRaw('users.name as username')
            ->selectRaw('(1 - (posts.embedding <=> ?::vector)) as similarity', [$embeddingString])
            ->whereNotNull('posts.embedding')
            ->orderByRaw('posts.embedding <=> ?::vector', [$embeddingString])
            ->limit(10)
            ->get();

        $userId = $request->user()->id;
        $results = $posts->map(function ($post) use ($userId) {
            $hasReacted = Interaction::where('user_id', $userId)
                ->where('post_id', $post->id)
                ->where('type', 'reaction')
                ->exists();

            return [
                'id' => $post->id,
                'username' => $post->username,
                'avatar_url' => null,
                'text' => $post->text,
                'image_url' => $post->image_url,
                'authenticity_score' => (float) $post->authenticity_score,
                'similarity' => (float) $post->similarity,
                'time_ago' => $post->created_at->diffForHumans(),
                'has_reacted' => $hasReacted,
                'created_at' => $post->created_at,
            ];
        });

        return response()->json($results);
    }

    /**
     * Heuristic to determine authenticity score based on text content.
     */
    private function calculateAuthenticityScore(string $text): float
    {
        $lowAuthenticityWords = [
            'buy now', 'promo', 'discount', 'limited offer', 'click link', 
            'subscribe', 'sale', 'shop', '10x productivity', 'secret hacks', 
            'make money', 'click here', 'follow me for more', 'ad', 'sponsor'
        ];

        $score = 1.0;
        $textLower = strtolower($text);

        foreach ($lowAuthenticityWords as $word) {
            if (str_contains($textLower, $word)) {
                $score -= 0.25;
            }
        }

        return (float) max(0.10, min(1.00, $score));
    }

    /**
     * Generate local unit-length 384d vector from text (deterministic fallback).
     */
    private function generateFallbackEmbedding(string $text): array
    {
        $hash = md5($text);
        $vec = [];
        for ($i = 0; $i < 384; $i++) {
            $charVal = ord($hash[$i % 32]);
            $vec[] = sin($i + $charVal);
        }
        $sumSq = array_sum(array_map(fn($x) => $x * $x, $vec));
        $norm = sqrt($sumSq);
        return array_map(fn($x) => $x / ($norm ?: 1.0), $vec);
    }

    /**
     * Compute the average embedding vector of posts the user positive-interacted with.
     */
    private function getUserInterestVector(int $userId): ?array
    {
        $userPosEmbeddings = DB::table('interactions')
            ->join('posts', 'interactions.post_id', '=', 'posts.id')
            ->where('interactions.user_id', $userId)
            ->whereIn('interactions.type', ['reaction', 'reply'])
            ->where('interactions.created_at', '>=', Carbon::now()->subDays(30))
            ->whereNotNull('posts.embedding')
            ->pluck('posts.embedding');

        if ($userPosEmbeddings->isEmpty()) {
            return null;
        }

        $averageVector = array_fill(0, 384, 0.0);
        $count = 0;

        foreach ($userPosEmbeddings as $emb) {
            if (is_string($emb)) {
                $emb = json_decode($emb, true);
            }
            if (is_array($emb) && count($emb) === 384) {
                for ($i = 0; $i < 384; $i++) {
                    $averageVector[$i] += $emb[$i];
                }
                $count++;
            }
        }

        if ($count === 0) {
            return null;
        }

        // Compute average
        for ($i = 0; $i < 384; $i++) {
            $averageVector[$i] /= $count;
        }

        // L2 normalize
        $sumSq = array_sum(array_map(fn($x) => $x * $x, $averageVector));
        $norm = sqrt($sumSq);
        if ($norm > 0) {
            $averageVector = array_map(fn($x) => $x / $norm, $averageVector);
        }

        return $averageVector;
    }
}
