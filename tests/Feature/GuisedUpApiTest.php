<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Post;
use App\Models\Interaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GuisedUpApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test post creation and embedding integration.
     */
    public function test_can_create_post_with_embedding()
    {
        $user = User::factory()->create();

        // Mock the Python service endpoint
        Http::fake([
            '*/embed' => Http::response([
                'embedding' => array_fill(0, 384, 0.1),
                'method' => 'sentence-transformers (all-MiniLM-L6-v2)'
            ], 200)
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/posts', [
                'text' => 'This is a genuine post about hiking in the forest.',
                'image_url' => 'https://example.com/hiking.jpg',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('text', 'This is a genuine post about hiking in the forest.')
            ->assertJsonPath('authenticity_score', 1.0);

        $this->assertDatabaseHas('posts', [
            'user_id' => $user->id,
            'text' => 'This is a genuine post about hiking in the forest.',
        ]);

        $post = Post::first();
        $this->assertNotNull($post->embedding);
        $this->assertCount(384, $post->embedding);
        $this->assertEquals(0.1, $post->embedding[0]);
    }

    /**
     * Test personalized feed ranking logic.
     */
    public function test_can_retrieve_personalized_feed_ranked_correctly()
    {
        $viewer = User::factory()->create();
        $author = User::factory()->create();

        // Create 2 posts by $author
        $post1 = Post::create([
            'user_id' => $author->id,
            'text' => 'Hiking post',
            'authenticity_score' => 0.9,
            'embedding' => array_fill(0, 384, 0.05),
            'created_at' => now()->subMinutes(10),
        ]);

        $post2 = Post::create([
            'user_id' => $author->id,
            'text' => 'Promo post BUY NOW discount!',
            'authenticity_score' => 0.25,
            'embedding' => array_fill(0, 384, 0.01),
            'created_at' => now()->subMinutes(5),
        ]);

        // Alice (viewer) interacts with $author's post1 (reaction)
        Interaction::create([
            'user_id' => $viewer->id,
            'post_id' => $post1->id,
            'type' => 'reaction',
            'created_at' => now()->subMinutes(8),
        ]);

        $response = $this->actingAs($viewer)
            ->getJson('/api/feed');

        $response->assertStatus(200)
            ->assertJsonStructure(['data', 'links', 'meta']);

        $feedData = $response->json('data');

        $this->assertCount(2, $feedData);
        // Post 1 should be ranked higher than Post 2 because of higher authenticity AND interaction!
        $this->assertEquals($post1->id, $feedData[0]['id']);
        $this->assertEquals(true, $feedData[0]['has_reacted']);
        $this->assertEquals(false, $feedData[1]['has_reacted']);
    }

    /**
     * Test semantic vector search.
     */
    public function test_can_search_posts_using_vector_similarity()
    {
        $user = User::factory()->create();

        // Create posts with distinct mock embeddings
        $post1 = Post::create([
            'user_id' => $user->id,
            'text' => 'Query matching post',
            'embedding' => array_fill(0, 384, 0.05), // near query
        ]);

        $post2 = Post::create([
            'user_id' => $user->id,
            'text' => 'Unrelated post',
            'embedding' => array_fill(0, 384, -0.05), // far from query
        ]);

        // Mock query vector from Python service to match $post1's embedding direction
        Http::fake([
            '*/embed' => Http::response([
                'embedding' => array_fill(0, 384, 0.05),
                'method' => 'sentence-transformers'
            ], 200)
        ]);

        $response = $this->actingAs($user)
            ->getJson('/api/search?q=Query matching');

        $response->assertStatus(200);

        $results = $response->json();
        $this->assertNotEmpty($results);
        $this->assertEquals($post1->id, $results[0]['id']);
    }
}
