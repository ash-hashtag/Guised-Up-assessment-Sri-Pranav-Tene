# Guised Up — Real Connections Feed

Guised Up is a modern social platform designed to help people show up authentically online — eliminating curated highlight reels, follower-count anxiety, and engagement-bait ranking.

This repository contains the full-stack developer take-home assessment, including:
1. **Technical Solution Document (TSD)** in [docs/TSD.md](file:///home/ash/Projects/guised-up-assessment/docs/TSD.md)
2. **Containerized Backend API** (Laravel 13.x/11.x + PostgreSQL with `pgvector` extension)
3. **Machine Learning Microservice** (FastAPI + SentenceTransformers)
4. **React Native Mobile Screen** (Feed Screen with search and infinite scroll) in `frontend/`
5. **Raw SQL Query Challenge solutions** in [sql/queries.sql](file:///home/ash/Projects/guised-up-assessment/sql/queries.sql)

---

## 1. System Architecture Overview

The system is fully containerized and runs locally with isolation:
- **Backend API (Laravel)**: The orchestrator. Handles token authentication (Laravel Sanctum), database migrations, seeder data, and logs user interactions. When a post is created, it calls the Python ML service to fetch the text's vector embedding, then writes it directly to PostgreSQL.
- **Database (PostgreSQL + pgvector)**: Acts as both the relational SQL database and the vector store. Enables hybrid SQL queries that combine relationship depth joins and vector cosine similarity search in a single pass.
- **Python ML Microservice (FastAPI)**: Serves a lightweight Uvicorn server generating 384-dimensional dense vectors using the Hugging Face `sentence-transformers/all-MiniLM-L6-v2` model.
  - *Resiliency Fallback:* If Python libraries or PyTorch CPU components are unavailable due to host system resources, the service automatically falls back to a deterministic 384d vector hashing generator, keeping the application fully functional.

---

## 2. Directory Structure

```
├── docker/                 # Custom Dockerfiles and shell scripts
├── docs/                   # Documentation and TSD
│   └── TSD.md              # Technical Solution Document
├── frontend/               # React Native Screen project
│   ├── App.js              # Entrypoint rendering FeedScreen
│   ├── FeedScreen.js       # Feed Screen with search & infinite scroll
│   └── package.json        # NPM packages configuration
├── python-ml/              # Python FastAPI ML service
│   ├── Dockerfile          
│   ├── main.py             # FastAPI app (SentenceTransformers + fallback)
│   └── requirements.txt    
├── sql/                    
│   └── queries.sql         # Raw SQL queries (D1, D2, D3, D4)
├── docker-compose.yml      # Docker Compose orchestration
└── routes/                 # Laravel routing definitions
```

---

## 3. Getting Started

### Prerequisites
- [Docker](https://www.docker.com/) and [Docker Compose](https://docs.docker.com/compose/)
- [Node.js](https://nodejs.org/) (for running the React Native mobile screen locally)

### Setup & Run
1. Clone the repository.
2. In the root directory, copy the environment file:
   ```bash
   cp .env.example .env
   ```
3. Build and launch the Docker containers in the background:
   ```bash
   docker compose up --build -d
   ```
4. **Automatic Seeding & Migrations:** The backend container's entrypoint script is programmed to automatically:
   - Run `composer install`
   - Wait for the PostgreSQL container to become healthy
   - Execute migrations (enabling the `pgvector` extension and creating tables/HNSW indexes)
   - Run the database seeder to insert test users, follow configurations, mock posts (with pre-computed vectors), and view/reaction interaction history.

5. You can view the docker container logs to verify they started successfully:
   ```bash
   docker compose logs -f
   ```

---

## 4. Test Users & Authentication

We seed 5 test users with pre-configured API tokens (Sanctum) for easy integration and API client testing:

| User | Email | Password | Pre-seeded Sanctum Token |
| --- | --- | --- | --- |
| **Alice Smith** | `alice@example.com` | `password` | `1|test-token` |
| **Bob Jones** | `bob@example.com` | `password` | `2|test-token` |
| **Charlie Brown** | `charlie@example.com` | `password` | `3|test-token` |
| **David Miller** | `david@example.com` | `password` | `4|test-token` |
| **Eve Davis** | `eve@example.com` | `password` | `5|test-token` |

- To authenticate your API queries, include the header:
  `Authorization: Bearer <token>`
- You can also call `POST /api/login` with `email` and `password` to obtain a token.

---

## 5. API Endpoints

All endpoints (except login) require Bearer Token Authentication.

- **`POST /api/login`**: Authenticate and retrieve token.
- **`POST /api/posts`**: Create a new post.
  - Body: `{"text": "your text here", "image_url": "optional image url"}`
  - Automatically computes an **authenticity score** (penalizes marketing words like "BUY", "PROMO") and fetches its vector embedding.
- **`GET /api/feed`**: Retrieves the personalized feed, paginated (20 per page).
  - Score is computed in real-time:
    $$Score = (3.0 \times Authenticity + 4.0 \times RelationshipDepth + 3.0 \times SemanticSimilarity) \times e^{-0.01 \times AgeInHours}$$
  - *Relationship Depth ($R$):* Computed by aggregation of views (1 pt), replies (3 pts), and reactions (5 pts) from the current user towards the post author, scaled by $\ln(1 + \text{Points})$.
  - *Semantic Similarity ($S$):* Computed as the cosine similarity between the post embedding and the user's *interest profile vector* (average embedding of posts the user has reacted to or replied to in the past 30 days). Defaults to `0.5` if no history exists.
- **`GET /api/search?q={query}`**: Natural language search.
  - Converts query text to vector and queries the database using pgvector's cosine distance (`<=>`), returning the top 10 most relevant matching posts inline.
- **`POST /api/interactions`**: Log user interaction.
  - Body: `{"post_id": 1, "type": "reaction"}` *(types: `view`, `reply`, `reaction`)*.

---

## 6. Running Frontend (React Native Screen)

The mobile screen is implemented inside the `frontend/` directory.

1. Navigate to the frontend directory:
   ```bash
   cd frontend
   ```
2. Install npm dependencies:
   ```bash
   npm install
   ```
3. Set the `API_BASE_URL` in [frontend/FeedScreen.js](file:///home/ash/Projects/guised-up-assessment/frontend/FeedScreen.js#L14) to your machine's local IP address or `localhost` depending on your testing setup:
   - For Android Emulator: `http://10.0.2.2:8000/api` (defaulted in code)
   - For iOS Simulator or web: `http://localhost:8000/api`
4. Start the React Native development bundler:
   ```bash
   npm run android  # For Android build
   # or
   npm run ios      # For iOS build
   ```

**UI Features:**
- Custom, premium slate/dark design (avoiding browser defaults).
- Pull-to-refresh to fetch updated ranking feed.
- Infinite scroll paginator (loads page 2, 3... when reaching screen bottom).
- Inline search bar at the top with semantic querying.
- Authenticity badges on post cards representing how unedited/genuine the content is.
- Instant, optimistic reaction state updates (Heart toggles on click, updates database in background).
- Error state banners with retry capabilities and loading skeletons.

---

## 7. SQL Challenges

The answers to the SQL challenges are located in [sql/queries.sql](file:///home/ash/Projects/guised-up-assessment/sql/queries.sql):
- **D1**: Query to rank top 10 most active users in the last 7 days.
- **D2**: Query to return posts from users a viewer interacts with most, ordered by frequency, limited to the last 30 days.
- **D3**: Query to detect posts with > 100 views but 0 reactions.
- **D4**: Query to flag potential spammers (> 20 posts in 24 hours).

*Note: These queries are fully compatible with the PostgreSQL schema and have been tested against the seeded database.*

---

## 8. Running Backend Tests

The backend includes a suite of feature tests verifying our core APIs, authentication, and ranking calculations.

To run the PHPUnit test suite:
```bash
docker compose exec backend php artisan test
```

This will run all feature tests under `tests/Feature/GuisedUpApiTest.php` and verify correctness.
