-- ====================================================================
-- GUISED UP — SQL CHALLENGES
-- File: sql/queries.sql
-- Database: PostgreSQL
-- ====================================================================

-- --------------------------------------------------------------------
-- D1: Top 10 Most Active Users (Last 7 Days)
-- Description: Returns the top 10 most active users in the last 7 days,
--              ranked by total interactions (views + replies + reactions).
-- --------------------------------------------------------------------
SELECT 
    u.id as user_id, 
    u.name, 
    u.email, 
    COUNT(i.id) as total_interactions
FROM users u
INNER JOIN interactions i ON u.id = i.user_id
WHERE i.created_at >= NOW() - INTERVAL '7 days'
GROUP BY u.id, u.name, u.email
ORDER BY total_interactions DESC
LIMIT 10;


-- --------------------------------------------------------------------
-- D2: Feed from Most Interacted-With Users (Last 30 Days)
-- Description: For a given user_id (e.g. :user_id), return all posts 
--              from users they interact with most, ordered by interaction
--              frequency descending, limited to posts from the last 30 days.
-- --------------------------------------------------------------------
-- Note: Replace ':user_id' with the actual authenticated user's ID at runtime.
WITH author_interactions AS (
    SELECT 
        p.user_id as author_id, 
        COUNT(i.id) as interaction_count
    FROM interactions i
    INNER JOIN posts p ON i.post_id = p.id
    WHERE i.user_id = :user_id
    GROUP BY p.user_id
)
SELECT 
    posts.id as post_id,
    posts.user_id as author_id,
    posts.text,
    posts.image_url,
    posts.authenticity_score,
    posts.created_at,
    ai.interaction_count as author_interaction_frequency
FROM posts
INNER JOIN author_interactions ai ON posts.user_id = ai.author_id
WHERE posts.created_at >= NOW() - INTERVAL '30 days'
ORDER BY ai.interaction_count DESC, posts.created_at DESC;


-- --------------------------------------------------------------------
-- D3: Popular but Unreacted Posts (Viewed > 100 times, 0 Reactions)
-- Description: Find any posts that have been viewed more than 100 times 
--              but have zero reactions. Return post_id, author_id, 
--              view_count, and created_at.
-- --------------------------------------------------------------------
SELECT 
    p.id as post_id, 
    p.user_id as author_id, 
    COUNT(CASE WHEN i.type = 'view' THEN 1 END) as view_count,
    p.created_at
FROM posts p
LEFT JOIN interactions i ON p.id = i.post_id
GROUP BY p.id, p.user_id, p.created_at
HAVING COUNT(CASE WHEN i.type = 'view' THEN 1 END) > 100
   AND COUNT(CASE WHEN i.type = 'reaction' THEN 1 END) = 0
ORDER BY view_count DESC;


-- --------------------------------------------------------------------
-- D4: Spam Detection (Users creating > 20 posts in 24 hours)
-- Description: Write a query that helps detect potential spam — users 
--              who have created more than 20 posts in the last 24 hours.
--              Include their email and post count.
-- --------------------------------------------------------------------
SELECT 
    u.id as user_id,
    u.email, 
    COUNT(p.id) as post_count
FROM users u
INNER JOIN posts p ON u.id = p.user_id
WHERE p.created_at >= NOW() - INTERVAL '24 hours'
GROUP BY u.id, u.email
HAVING COUNT(p.id) > 20
ORDER BY post_count DESC;
