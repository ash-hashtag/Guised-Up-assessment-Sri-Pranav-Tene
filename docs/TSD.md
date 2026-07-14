# Technical Solution Document (TSD)
**Project**: Guised Up — Real Connections Feed
**Version**: 1.0.0
**Author**: Antigravity AI (on behalf of Full-Stack Developer)

---

## 1. System Architecture

The application is structured as a containerized multi-service architecture using Docker Compose for local isolation and ease of reproducibility.

```mermaid
graph TD
    User[React Native App / Mobile Screen] -->|HTTP REST + JSON| Laravel[Laravel API Gateway / main API]
    Laravel -->|SQL Queries| Postgres[(PostgreSQL + pgvector)]
    Laravel -->|HTTP POST /embed| PythonML[Python ML Service]
    PythonML -->|Local Model (MiniLM)| Embedding[384d Vector Embedding]
```

### Components:
1. **Frontend (React Native Screen)**:
   - A single-screen mobile UI for the "Real Connections Feed".
   - Interacts with the Laravel API.
   - Implements infinite scrolling, live reactions, and natural language vector-based search.
2. **Main API Layer (Laravel)**:
   - Built on Laravel 11.x (PHP 8.2+).
   - Responsible for authentication (Laravel Sanctum), CRUD for posts, logging interactions, and orchestrating the feed ranking and search queries.
   - Acts as the orchestrator: when a post is created, it calls the Python ML service to get its vector embedding, then saves the post (and embedding) directly to the PostgreSQL database.
3. **Database & Vector Store (PostgreSQL with `pgvector`)**:
   - A single, unified PostgreSQL instance with the `pgvector` extension.
   - Using a unified database reduces architectural complexity, eliminates network overhead between DB and vector store, and allows combining relational SQL filtering (follows, interaction histories) with vector similarity searches in a single query.
4. **Machine Learning Microservice (Python / FastAPI)**:
   - A lightweight FastAPI application running Python 3.11+.
   - Generates 384-dimensional dense vector embeddings using the `sentence-transformers/all-MiniLM-L6-v2` model.
   - If offline or constrained by hardware, it falls back to a deterministic hashing/similarity fallback to ensure the app continues to work without failing.

---

## 2. Database Schema Design

We use a PostgreSQL database. Below are the tables, relationships, and indexes optimized for feed retrieval and ranking.

### Entity-Relationship Diagram

```mermaid
erDiagram
    USERS ||--o{ POSTS : writes
    USERS ||--o{ INTERACTIONS : performs
    USERS ||--o{ FOLLOWS : follows
    POSTS ||--o{ INTERACTIONS : receives
```

### Table Definitions & Indexes

#### 1. `users`
Represents the user profiles.
- `id` (bigint, PK)
- `name` (varchar)
- `email` (varchar, Unique)
- `password` (varchar)
- `created_at` (timestamp)
- `updated_at` (timestamp)

#### 2. `posts`
Represents posts made by users.
- `id` (bigint, PK)
- `user_id` (bigint, FK -> `users.id`, Indexed)
- `text` (text)
- `image_url` (varchar, nullable)
- `authenticity_score` (decimal(3,2)) — Value between `0.00` and `1.00`. Represents signals such as fewer filters, unedited images, and genuine text.
- `embedding` (vector(384)) — High-dimensional representation of `text` for semantic matching.
- `created_at` (timestamp, Indexed)
- `updated_at` (timestamp)

*Indexes:*
- `posts_user_id_foreign` on `user_id` (B-Tree)
- `posts_created_at_index` on `created_at` (B-Tree)
- `posts_embedding_cosine_idx` (HNSW vector index) using `vector_cosine_ops` for fast semantic similarity lookups.

#### 3. `interactions`
Logs user interactions with posts (crucial for "Relationship Depth" and SQL challenges).
- `id` (bigint, PK)
- `user_id` (bigint, FK -> `users.id`, Indexed)
- `post_id` (bigint, FK -> `posts.id`, Indexed)
- `type` (varchar) — `view`, `reply`, or `reaction`.
- `created_at` (timestamp, Indexed)
- `updated_at` (timestamp)

*Indexes:*
- `interactions_user_id_post_id_index` on `(user_id, post_id)` (B-Tree) — optimized for querying interactions between specific users.
- `interactions_created_at_index` on `created_at` (B-Tree) — optimized for filtering interactions in the last 7 or 30 days.

#### 4. `follows`
Represents the social graph (who follows whom).
- `id` (bigint, PK)
- `follower_id` (bigint, FK -> `users.id`, Indexed)
- `followee_id` (bigint, FK -> `users.id`, Indexed)
- `created_at` (timestamp)
- `updated_at` (timestamp)

*Indexes:*
- Unique index on `(follower_id, followee_id)` (B-Tree).

---

## 3. Vector Embeddings & Vector DB Selection

### DB Selection: **pgvector (PostgreSQL)**
We chose **pgvector** over standalone vector databases (like Pinecone or Qdrant) for the following reasons:
1. **Transactional Integrity (ACID)**: Embeddings are stored alongside relation data in a single transaction. We don't have to handle out-of-sync issues between a primary database and a secondary vector index.
2. **Hybrid Queries**: Our feed ranking algorithm combines relation signals (relationship depth based on interactions) and vector signals (semantic similarity). pgvector allows combining these in a single SQL query with JOINs, rather than querying a vector DB, fetching post IDs, and then querying SQL.
3. **No External Dependencies / Costs**: pgvector runs locally in Docker, making the take-home assessment completely self-contained and reproducible.
4. **Performance**: pgvector supports HNSW (Hierarchical Navigable Small World) indexes which offer fast approximate nearest neighbor search with high recall.

### Embeddings Pipeline: **sentence-transformers (all-MiniLM-L6-v2)**
- **Model**: `all-MiniLM-L6-v2` (384 dimensions). It is extremely lightweight (80MB), fast on CPU, and highly accurate for sentence/paragraph-level semantic similarity.
- **Workflow**:
  1. The user publishes a post: `POST /api/posts`.
  2. The Laravel backend calls the Python ML service: `POST /embed` with the post's text.
  3. The Python ML service loads the model (cached in memory) and returns a 384-dimensional float array.
  4. Laravel saves the post to `posts` table, writing the array to the `embedding` column.

---

## 4. API Design

All endpoints require Sanctum token authentication.

### 1. `POST /api/posts`
Creates a new post.
- **Headers**: `Authorization: Bearer <token>`, `Accept: application/json`
- **Request Body**:
  ```json
  {
    "text": "Just enjoying a quiet walk in the park, no filters needed.",
    "image_url": "https://example.com/uploads/photo1.jpg"
  }
  ```
- **Response** (`201 Created`):
  ```json
  {
    "id": 42,
    "user_id": 2,
    "text": "Just enjoying a quiet walk in the park, no filters needed.",
    "image_url": "https://example.com/uploads/photo1.jpg",
    "authenticity_score": 0.95,
    "created_at": "2026-07-14T11:30:00.000000Z"
  }
  ```

### 2. `GET /api/feed`
Retrieves the personalized feed for the logged-in user.
- **Parameters**: `page` (default `1`, paginated to 20 posts per page).
- **Response** (`200 OK`):
  ```json
  {
    "data": [
      {
        "id": 42,
        "username": "jane_doe",
        "avatar_url": null,
        "text": "Just enjoying a quiet walk in the park, no filters needed.",
        "image_url": "https://example.com/uploads/photo1.jpg",
        "authenticity_score": 0.95,
        "score": 8.42,
        "time_ago": "5 mins ago",
        "has_reacted": false,
        "created_at": "2026-07-14T11:30:00.000000Z"
      }
    ],
    "links": {
      "next": "/api/feed?page=2"
    },
    "meta": {
      "current_page": 1,
      "per_page": 20
    }
  }
  ```

### 3. `GET /api/search?q={query}`
Searches the feed semantically.
- **Parameters**: `q` (search text).
- **Response** (`200 OK`):
  ```json
  {
    "data": [
      {
        "id": 12,
        "username": "traveler_bob",
        "text": "Missed my train and got lost in a small Italian town. Ended up eating the best pasta of my life.",
        "similarity": 0.81,
        "time_ago": "3 days ago"
      }
    ]
  }
  ```

### 4. `POST /api/interactions`
Logs user interaction against a post.
- **Request Body**:
  ```json
  {
    "post_id": 42,
    "type": "reaction" 
  }
  ```
  *(Valid types: `view`, `reply`, `reaction`)*
- **Response** (`201 Created`):
  ```json
  {
    "status": "success",
    "message": "Interaction logged successfully."
  }
  ```

---

## 5. Feed Ranking Algorithm

### Plain English Explanation
The feed ranking algorithm calculates a dynamic score for each post relative to the viewing user.
1. **Authenticity Score ($A$)**: Extracted from the post metadata (e.g. `authenticity_score` from 0.0 to 1.0). Posts with raw pictures, fewer filters, and non-marketing language get higher scores.
2. **Relationship Depth ($R$)**: Measures how much the viewer interacts with the author of the post. We look at the past 30 days of interactions (views, replies, reactions) by the viewer towards this author.
   - Weighting: Reaction = 5 points, Reply = 3 points, View = 1 point.
   - Normalized using $\ln(1 + \text{TotalPoints})$ to prevent hyper-active relationships from completely dominating the feed.
3. **Semantic Similarity ($S$)**: We calculate the user's "interest profile vector" by averaging the embeddings of posts they reacted to or replied to in the past 30 days. We then calculate the cosine similarity between the post's embedding and the user's profile vector. If the user has no interaction history, we default this similarity to `0.5` (neutral).
4. **Time Decay ($D$)**: We apply an exponential decay based on the age of the post in hours.
   - Formula: $e^{-\lambda \times t}$ where $t$ is the age of the post in hours, and $\lambda = 0.01$ (decay coefficient). This ensures newer posts are preferred, but highly authentic, highly relevant posts from close friends remain near the top for longer.

### Mathematical Formulation
$$Score = (w_A \times A + w_R \times R + w_S \times S) \times e^{-\lambda \times t}$$

*Weights chosen:*
- $w_A = 3.0$ (High priority on Authenticity)
- $w_R = 4.0$ (High priority on actual relationship)
- $w_S = 3.0$ (Semantic similarity to preferred content)
- $\lambda = 0.01$ (Gradual decay over days)

### Algorithm Pseudocode

```python
def calculate_feed(user_id, page, limit=20):
    # 1. Get the list of all posts (or posts from follows + general posts to rank)
    posts = db.query("SELECT * FROM posts WHERE created_at > NOW() - INTERVAL '30 days'")
    
    # 2. Get user's interaction weights for all post authors
    # Weight: reaction = 5, reply = 3, view = 1
    relationship_points = db.query('''
        SELECT posts.user_id as author_id,
               SUM(CASE WHEN type = 'reaction' THEN 5 
                        WHEN type = 'reply' THEN 3 
                        ELSE 1 END) as total_points
        FROM interactions
        JOIN posts ON interactions.post_id = posts.id
        WHERE interactions.user_id = :user_id 
          AND interactions.created_at > NOW() - INTERVAL '30 days'
        GROUP BY posts.user_id
    ''')
    
    # Map points to relationship score: ln(1 + points)
    relationship_scores = {}
    for row in relationship_points:
        relationship_scores[row.author_id] = ln(1 + row.total_points)
        
    # 3. Get user's interest profile vector
    user_positive_posts = db.query('''
        SELECT posts.embedding 
        FROM interactions
        JOIN posts ON interactions.post_id = posts.id
        WHERE interactions.user_id = :user_id 
          AND interactions.type IN ('reaction', 'reply')
          AND interactions.created_at > NOW() - INTERVAL '30 days'
    ''')
    
    if len(user_positive_posts) > 0:
        user_interest_vector = average_vectors([p.embedding for p in user_positive_posts])
    else:
        user_interest_vector = None # fallback to neutral similarity
        
    # 4. Rank each post
    ranked_posts = []
    for post in posts:
        # A. Authenticity score
        A = post.authenticity_score
        
        # B. Relationship Depth
        points = relationship_scores.get(post.user_id, 0)
        R = points # already ln(1+x) scaled
        
        # C. Semantic Similarity
        if user_interest_vector is not None:
            S = cosine_similarity(post.embedding, user_interest_vector)
        else:
            S = 0.5 # Neutral
            
        # D. Time Decay (t in hours)
        t = (now() - post.created_at).total_seconds() / 3600
        decay = exp(-0.01 * t)
        
        # Calculate Final Score
        final_score = (3.0 * A + 4.0 * R + 3.0 * S) * decay
        
        ranked_posts.append({
            "post": post,
            "score": final_score
        })
        
    # Sort posts descending by score and paginate
    ranked_posts.sort(key=lambda x: x["score"], reverse=True)
    return paginate(ranked_posts, page, limit)
```

In the actual implementation, we will push as much of this computation into SQL as possible using PostgreSQL's vector operations and window functions, ensuring low latency and sub-millisecond query execution.

---

## 6. AI Agentic Tools Usage
- **Tools**: Google DeepMind's Antigravity (Gemini 3.5 Flash) was utilized as the primary coding agent.
- **Workflow**:
  - Automatically read the PDF requirements, converted the screenshots and text, and extracted all evaluation dimensions.
  - Drafted the architecture design, database migration files, and Docker configurations.
  - Used pair-programming patterns to coordinate backend code generation and frontend components creation.

---

## 7. Trade-offs and Assumptions
1. **Cold Start Problem**:
   - *Assumption*: When a user is new (has no interaction history and has not followed anyone), they will see posts ranked primarily by their authenticity score and time decay, with semantic similarity defaulted to `0.5`.
2. **Local Machine Hardware Limits**:
   - *Trade-off*: Running full deep learning models inside Docker on a local system can consume significant CPU/Memory resources. To address this, the Python ML microservice will use the highly optimized `all-MiniLM-L6-v2` model from `sentence-transformers` via a FastAPI wrapper, caching the model in RAM. In case of CPU/Memory exhaustion, we include a fallback vector generation strategy using character hashing and text features, guaranteeing that the application is fully functional under any constraints.
3. **No Auth in Python Service**:
   - *Assumption*: The Python ML microservice is an internal service that does not expose endpoints publicly. Therefore, it does not require authentication and is only reachable from the Laravel container.
