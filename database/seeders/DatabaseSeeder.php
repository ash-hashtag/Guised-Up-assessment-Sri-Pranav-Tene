<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Post;
use App\Models\Follow;
use App\Models\Interaction;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Carbon\Carbon;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // 1. Create Users
        $users = [];
        $names = ['Alice Smith', 'Bob Jones', 'Charlie Brown', 'David Miller', 'Eve Davis'];
        $emails = ['alice@example.com', 'bob@example.com', 'charlie@example.com', 'david@example.com', 'eve@example.com'];

        foreach ($names as $i => $name) {
            $user = User::create([
                'name' => $name,
                'email' => $emails[$i],
                'password' => Hash::make('password'),
            ]);
            \DB::table('personal_access_tokens')->insert([
                'id' => $i + 1,
                'tokenable_type' => 'App\\Models\\User',
                'tokenable_id' => $user->id,
                'name' => 'test-token',
                'token' => hash('sha256', $i === 0 ? 'test-token' : 'test-token-' . $user->id),
                'abilities' => '["*"]',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $users[] = $user;
        }

        $alice = $users[0];
        $bob = $users[1];
        $charlie = $users[2];
        $david = $users[3];
        $eve = $users[4];

        // 2. Create Follows
        // Alice follows Bob and Charlie
        Follow::create(['follower_id' => $alice->id, 'followee_id' => $bob->id]);
        Follow::create(['follower_id' => $alice->id, 'followee_id' => $charlie->id]);
        // Bob follows Alice and Charlie
        Follow::create(['follower_id' => $bob->id, 'followee_id' => $alice->id]);
        Follow::create(['follower_id' => $bob->id, 'followee_id' => $charlie->id]);
        // Charlie follows Alice and Bob
        Follow::create(['follower_id' => $charlie->id, 'followee_id' => $alice->id]);
        Follow::create(['follower_id' => $charlie->id, 'followee_id' => $bob->id]);
        // Eve follows Alice
        Follow::create(['follower_id' => $eve->id, 'followee_id' => $alice->id]);

        // 3. Helper to generate a semantic embedding using the Python ML service, with fallback to local md5
        $genEmbedding = function($text) {
            try {
                $response = \Illuminate\Support\Facades\Http::timeout(5)
                    ->post('http://python-ml:8001/embed', ['text' => $text]);

                if ($response->successful()) {
                    return $response->json('embedding');
                }
            } catch (\Exception $e) {
                // Fallback to local md5 generator below
            }

            $hash = md5($text);
            $vec = [];
            for ($i = 0; $i < 384; $i++) {
                $charVal = ord($hash[$i % 32]);
                $vec[] = sin($i + $charVal);
            }
            $sumSq = array_sum(array_map(fn($x) => $x * $x, $vec));
            $norm = sqrt($sumSq);
            return array_map(fn($x) => $x / ($norm ?: 1.0), $vec);
        };

        // 4. Create Posts with descriptive content
        $postsData = [
            [
                'user' => $bob,
                'text' => 'Just hiked up the mountain! Completely exhausted but the views are raw and unfiltered. No makeup, no filters, just nature.',
                'image_url' => 'https://images.unsplash.com/photo-1464822759023-fed622ff2c3b',
                'authenticity_score' => 0.95,
                'created_at' => Carbon::now()->subMinutes(15),
            ],
            [
                'user' => $charlie,
                'text' => 'Had a terrible day today. Burnt the dinner and spilled coffee on my laptop. Authenticity is showing the low moments too.',
                'image_url' => null,
                'authenticity_score' => 0.98,
                'created_at' => Carbon::now()->subHours(2),
            ],
            [
                'user' => $bob,
                'text' => 'Amazing coffee at this local cafe. They roast their own beans right in front of you. Truly authentic experience.',
                'image_url' => 'https://images.unsplash.com/photo-1509042239860-f550ce710b93',
                'authenticity_score' => 0.85,
                'created_at' => Carbon::now()->subHours(5),
            ],
            [
                'user' => $alice,
                'text' => 'Spent the morning writing code and listening to the rain. Simple pleasures of a slow Tuesday.',
                'image_url' => null,
                'authenticity_score' => 0.90,
                'created_at' => Carbon::now()->subHours(10),
            ],
            [
                'user' => $eve,
                'text' => 'BUY MY COURSE! 10x your productivity today using these secret hacks! Limited discount inside!',
                'image_url' => 'https://example.com/promo.jpg',
                'authenticity_score' => 0.20,
                'created_at' => Carbon::now()->subHours(12),
            ],
            [
                'user' => $charlie,
                'text' => 'Funny travel stories: Last week in Rome, I asked for directions in my broken Italian and ended up at a local wedding. They fed me pasta!',
                'image_url' => 'https://images.unsplash.com/photo-1552832230-c0197dd311b5',
                'authenticity_score' => 0.92,
                'created_at' => Carbon::now()->subDays(2),
            ]
        ];

        $posts = [];
        foreach ($postsData as $data) {
            $posts[] = Post::create([
                'user_id' => $data['user']->id,
                'text' => $data['text'],
                'image_url' => $data['image_url'],
                'authenticity_score' => $data['authenticity_score'],
                'embedding' => $genEmbedding($data['text']),
                'created_at' => $data['created_at'],
                'updated_at' => $data['created_at'],
            ]);
        }

        // D3 Test Case: Post viewed > 100 times but zero reactions
        $unpopularPost = Post::create([
            'user_id' => $bob->id,
            'text' => 'A very controversial opinion that nobody liked, but many clicked to read.',
            'image_url' => null,
            'authenticity_score' => 0.50,
            'embedding' => $genEmbedding('controversial opinion'),
            'created_at' => Carbon::now()->subDays(3),
            'updated_at' => Carbon::now()->subDays(3),
        ]);

        // Add 105 views (interactions of type 'view') for this post
        for ($i = 0; $i < 105; $i++) {
            Interaction::create([
                'user_id' => $users[$i % 5]->id,
                'post_id' => $unpopularPost->id,
                'type' => 'view',
                'created_at' => Carbon::now()->subDays(3)->addMinutes($i),
            ]);
        }

        // 5. Create general interactions to seed relationship depth & SQL queries
        // Alice interacts with Bob a lot
        foreach ($posts as $post) {
            if ($post->user_id === $bob->id) {
                Interaction::create([
                    'user_id' => $alice->id,
                    'post_id' => $post->id,
                    'type' => 'view',
                    'created_at' => Carbon::now()->subDays(1),
                ]);
                Interaction::create([
                    'user_id' => $alice->id,
                    'post_id' => $post->id,
                    'type' => 'reaction',
                    'created_at' => Carbon::now()->subMinutes(30),
                ]);
                Interaction::create([
                    'user_id' => $alice->id,
                    'post_id' => $post->id,
                    'type' => 'reply',
                    'created_at' => Carbon::now()->subMinutes(10),
                ]);
            }
            if ($post->user_id === $charlie->id) {
                Interaction::create([
                    'user_id' => $alice->id,
                    'post_id' => $post->id,
                    'type' => 'view',
                    'created_at' => Carbon::now()->subDays(1),
                ]);
                Interaction::create([
                    'user_id' => $alice->id,
                    'post_id' => $post->id,
                    'type' => 'reaction',
                    'created_at' => Carbon::now()->subHours(1),
                ]);
            }
        }

        // Bob interacts with Alice
        foreach ($posts as $post) {
            if ($post->user_id === $alice->id) {
                Interaction::create([
                    'user_id' => $bob->id,
                    'post_id' => $post->id,
                    'type' => 'view',
                    'created_at' => Carbon::now()->subHours(4),
                ]);
                Interaction::create([
                    'user_id' => $bob->id,
                    'post_id' => $post->id,
                    'type' => 'reaction',
                    'created_at' => Carbon::now()->subHours(2),
                ]);
            }
        }

        // 6. D4 Test Case: David (david@example.com) is a potential spammer
        // David has created 22 posts in the last 24 hours
        for ($i = 1; $i <= 22; $i++) {
            Post::create([
                'user_id' => $david->id,
                'text' => "Spam message number {$i} from David. Completely identical and annoying text.",
                'image_url' => null,
                'authenticity_score' => 0.10,
                'embedding' => $genEmbedding("Spam message {$i}"),
                'created_at' => Carbon::now()->subHours(23)->addMinutes($i * 10),
                'updated_at' => Carbon::now()->subHours(23)->addMinutes($i * 10),
            ]);
        }
    }
}

