import React, { useState, useEffect, useCallback } from 'react';
import {
  StyleSheet,
  Text,
  View,
  FlatList,
  TextInput,
  TouchableOpacity,
  ActivityIndicator,
  Image,
  StatusBar,
  RefreshControl,
  Dimensions,
  NativeModules,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';


const { width } = Dimensions.get('window');

// Dynamically resolve API base URL from the Metro bundler host IP
const getApiBaseUrl = () => {
  const scriptURL = NativeModules.SourceCode?.scriptURL;
  if (scriptURL) {
    const match = scriptURL.match(/^https?:\/\/([^:/]+)(:\d+)?/);
    if (match) {
      const host = match[1];
      return `http://${host}:8000/api`;
    }
  }
  // Fallback to local IP if scriptURL is unavailable
  return 'http://192.168.1.65:8000/api';
};

const API_BASE_URL = getApiBaseUrl();
const SEED_TOKEN = '1|test-token'; // We can pre-authenticate for demo/test simplicity

// PostCard function component (to safely use React hooks like useEffect inside list items)
const PostCard = ({ item, handlePostViewed, handleToggleReaction }) => {
  const initials = item.username ? item.username.substring(0, 2).toUpperCase() : 'GU';
  const isAuthentic = item.authenticity_score >= 0.75;

  useEffect(() => {
    handlePostViewed(item.id);
  }, [item.id, handlePostViewed]);

  return (
    <View style={styles.card}>
      {/* Card Header */}
      <View style={styles.cardHeader}>
        <View style={styles.avatar}>
          <Text style={styles.avatarText}>{initials}</Text>
        </View>
        <View style={styles.headerTextContainer}>
          <Text style={styles.username}>@{item.username || 'anonymous'}</Text>
          <Text style={styles.timeAgo}>{item.time_ago}</Text>
        </View>

        {/* Authenticity Badge */}
        <View style={[
          styles.badge,
          isAuthentic ? styles.badgeAuthentic : styles.badgeUnauthentic
        ]}>
          <Text style={[
            styles.badgeText,
            isAuthentic ? styles.badgeTextAuthentic : styles.badgeTextUnauthentic
          ]}>
            {Math.round(item.authenticity_score * 100)}% Authentic
          </Text>
        </View>
      </View>

      {/* Post Text */}
      <Text style={styles.postText}>{item.text}</Text>

      {/* Post Image (optional) */}
      {item.image_url && (
        <Image
          source={{ uri: item.image_url }}
          style={styles.postImage}
          resizeMode="cover"
        />
      )}

      {/* Card Actions Footer */}
      <View style={styles.cardFooter}>
        <TouchableOpacity
          style={[
            styles.reactButton,
            item.has_reacted && styles.reactButtonActive
          ]}
          onPress={() => handleToggleReaction(item)}
          activeOpacity={0.7}
        >
          <Text style={[
            styles.reactButtonText,
            item.has_reacted && styles.reactButtonTextActive
          ]}>
            {item.has_reacted ? '❤️ Reacted' : '🤍 React'}
          </Text>
        </TouchableOpacity>

        {item.similarity !== undefined && (
          <Text style={styles.similarityScore}>
            Match: {Math.round(item.similarity * 100)}%
          </Text>
        )}
      </View>
    </View>
  );
};

export default function FeedScreen() {
  const [posts, setPosts] = useState([]);
  const [searchQuery, setSearchQuery] = useState('');
  const [searchResults, setSearchResults] = useState(null);
  
  // States
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadingMore, setLoadingMore] = useState(false);
  const [searching, setSearching] = useState(false);
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(true);
  const [error, setError] = useState(null);

  // Load feed helper
  const fetchFeed = useCallback(async (pageNum, isRefresh = false) => {
    try {
      if (pageNum === 1 && !isRefresh) setLoading(true);
      if (pageNum > 1) setLoadingMore(true);
      setError(null);

      const response = await fetch(`${API_BASE_URL}/feed?page=${pageNum}`, {
        method: 'GET',
        headers: {
          'Authorization': `Bearer ${SEED_TOKEN}`,
          'Accept': 'application/json',
          'Content-Type': 'application/json',
        },
      });

      if (!response.ok) {
        throw new Error(`Server returned status ${response.status}`);
      }

      const data = await response.json();
      
      const newPosts = data.data || [];
      const nextPageUrl = data.links?.next;

      setPosts(prev => isRefresh ? newPosts : [...prev, ...newPosts]);
      setHasMore(!!nextPageUrl);
      setPage(pageNum);
    } catch (err) {
      console.error('Fetch feed error:', err);
      setError('Could not load feed. Make sure the backend server is running.');
    } finally {
      setLoading(false);
      setRefreshing(false);
      setLoadingMore(false);
    }
  }, []);

  // Initialize
  useEffect(() => {
    fetchFeed(1);
  }, [fetchFeed]);

  // Pull-to-refresh
  const handleRefresh = () => {
    setRefreshing(true);
    setSearchQuery('');
    setSearchResults(null);
    fetchFeed(1, true);
  };

  // Infinite Scroll (Load more)
  const handleLoadMore = () => {
    if (!loading && !loadingMore && hasMore && !error && !searchQuery) {
      fetchFeed(page + 1);
    }
  };

  // Natural Language Search handler
  const handleSearch = async (text) => {
    setSearchQuery(text);
    if (!text.trim()) {
      setSearchResults(null);
      return;
    }

    setSearching(true);
    setError(null);

    try {
      const response = await fetch(`${API_BASE_URL}/search?q=${encodeURIComponent(text)}`, {
        method: 'GET',
        headers: {
          'Authorization': `Bearer ${SEED_TOKEN}`,
          'Accept': 'application/json',
        },
      });

      if (!response.ok) {
        throw new Error(`Search error status ${response.status}`);
      }

      const data = await response.json();
      setSearchResults(data);
    } catch (err) {
      console.error('Search error:', err);
      setError('Search failed. Check your database / ML container.');
    } finally {
      setSearching(false);
    }
  };

  // Log interaction view/reaction
  const handleInteract = async (postId, type) => {
    try {
      const response = await fetch(`${API_BASE_URL}/interactions`, {
        method: 'POST',
        headers: {
          'Authorization': `Bearer ${SEED_TOKEN}`,
          'Accept': 'application/json',
          'Content-Type': 'application/json',
        },
        body: JSON.stringify({
          post_id: postId,
          type: type,
        }),
      });
      return response.ok;
    } catch (err) {
      console.error('Log interaction failed:', err);
      return false;
    }
  };

  // Toggle reaction (like)
  const handleToggleReaction = async (post) => {
    const wasReacted = post.has_reacted;
    const targetId = post.id;

    // 1. Optimistic UI update
    const updateList = (list) =>
      list.map(p => {
        if (p.id === targetId) {
          return {
            ...p,
            has_reacted: !wasReacted,
          };
        }
        return p;
      });

    if (searchResults) {
      setSearchResults(updateList(searchResults));
    } else {
      setPosts(updateList(posts));
    }

    // 2. Call API in background
    const success = await handleInteract(targetId, 'reaction');
    if (!success) {
      // Revert if API fails
      const revertList = (list) =>
        list.map(p => {
          if (p.id === targetId) {
            return {
              ...p,
              has_reacted: wasReacted,
            };
          }
          return p;
        });

      if (searchResults) {
        setSearchResults(revertList(searchResults));
      } else {
        setPosts(revertList(posts));
      }
    }
  };

  // Log post view interaction on mount
  const handlePostViewed = (postId) => {
    handleInteract(postId, 'view');
  };

  // Post Card Item component
  const renderPostItem = ({ item }) => (
    <PostCard 
      item={item} 
      handlePostViewed={handlePostViewed} 
      handleToggleReaction={handleToggleReaction} 
    />
  );

  // Render Footer loading loader
  const renderFooter = () => {
    if (!loadingMore) return null;
    return (
      <View style={styles.footerLoader}>
        <ActivityIndicator size="small" color="#6366f1" />
      </View>
    );
  };

  // Render Empty Feed Screen
  const renderEmptyState = () => {
    if (loading || searching) return null;
    return (
      <View style={styles.emptyContainer}>
        <Text style={styles.emptyTitle}>No posts found</Text>
        <Text style={styles.emptySubtitle}>
          {searchQuery ? 'Try another search query.' : 'Be the first to post something authentic!'}
        </Text>
      </View>
    );
  };

  return (
    <SafeAreaView style={styles.container}>
      <StatusBar barStyle="light-content" backgroundColor="#0f172a" />
      
      {/* App Header */}
      <View style={styles.appHeader}>
        <Text style={styles.logo}>guised up</Text>
        <Text style={styles.tagline}>real people • real connections</Text>
      </View>

      {/* Search Bar */}
      <View style={styles.searchContainer}>
        <TextInput
          style={styles.searchInput}
          placeholder="Search semantically (e.g. funny travel)..."
          placeholderTextColor="#64748b"
          value={searchQuery}
          onChangeText={handleSearch}
          clearButtonMode="while-editing"
        />
        {searching && (
          <ActivityIndicator style={styles.searchLoader} size="small" color="#6366f1" />
        )}
      </View>

      {/* Error state */}
      {error && (
        <View style={styles.errorBanner}>
          <Text style={styles.errorText}>{error}</Text>
          <TouchableOpacity 
            style={styles.retryButton}
            onPress={() => searchQuery ? handleSearch(searchQuery) : fetchFeed(1)}
          >
            <Text style={styles.retryButtonText}>Retry</Text>
          </TouchableOpacity>
        </View>
      )}

      {/* Initial load indicator */}
      {loading && !refreshing ? (
        <View style={styles.centerContainer}>
          <ActivityIndicator size="large" color="#6366f1" />
          <Text style={styles.loadingText}>Loading authentic feed...</Text>
        </View>
      ) : (
        <FlatList
          data={searchResults !== null ? searchResults : posts}
          keyExtractor={(item) => item.id.toString()}
          renderItem={renderPostItem}
          contentContainerStyle={styles.feedContent}
          refreshControl={
            <RefreshControl
              refreshing={refreshing}
              onRefresh={handleRefresh}
              tintColor="#6366f1"
              colors={['#6366f1']}
              progressBackgroundColor="#1e293b"
            />
          }
          onEndReached={handleLoadMore}
          onEndReachedThreshold={0.3}
          ListFooterComponent={renderFooter}
          ListEmptyComponent={renderEmptyState}
          showsVerticalScrollIndicator={false}
        />
      )}
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: '#0f172a', // Sleek dark slate background
  },
  appHeader: {
    paddingHorizontal: 20,
    paddingTop: 15,
    paddingBottom: 10,
    borderBottomWidth: 1,
    borderBottomColor: '#1e293b',
  },
  logo: {
    fontSize: 26,
    fontWeight: '900',
    color: '#ffffff',
    letterSpacing: -1,
    textAlign: 'center',
  },
  tagline: {
    fontSize: 12,
    color: '#64748b',
    textAlign: 'center',
    marginTop: 2,
    textTransform: 'uppercase',
    letterSpacing: 1.5,
  },
  searchContainer: {
    margin: 15,
    position: 'relative',
  },
  searchInput: {
    backgroundColor: '#1e293b',
    color: '#ffffff',
    paddingVertical: 12,
    paddingHorizontal: 16,
    borderRadius: 24,
    fontSize: 15,
    borderWidth: 1,
    borderColor: '#334155',
  },
  searchLoader: {
    position: 'absolute',
    right: 15,
    top: 14,
  },
  feedContent: {
    paddingHorizontal: 15,
    paddingBottom: 30,
  },
  centerContainer: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    padding: 20,
  },
  loadingText: {
    color: '#94a3b8',
    marginTop: 10,
    fontSize: 15,
  },
  card: {
    backgroundColor: '#1e293b',
    borderRadius: 16,
    padding: 16,
    marginBottom: 16,
    borderWidth: 1,
    borderColor: '#334155',
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.1,
    shadowRadius: 4,
    elevation: 3,
  },
  cardHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 12,
  },
  avatar: {
    width: 40,
    height: 40,
    borderRadius: 20,
    backgroundColor: '#4f46e5',
    justifyContent: 'center',
    alignItems: 'center',
    marginRight: 10,
  },
  avatarText: {
    color: '#ffffff',
    fontSize: 16,
    fontWeight: 'bold',
  },
  headerTextContainer: {
    flex: 1,
  },
  username: {
    color: '#ffffff',
    fontSize: 15,
    fontWeight: '700',
  },
  timeAgo: {
    color: '#64748b',
    fontSize: 12,
    marginTop: 2,
  },
  badge: {
    paddingHorizontal: 10,
    paddingVertical: 4,
    borderRadius: 12,
  },
  badgeAuthentic: {
    backgroundColor: 'rgba(16, 185, 129, 0.15)',
    borderWidth: 1,
    borderColor: '#10b981',
  },
  badgeUnauthentic: {
    backgroundColor: 'rgba(239, 68, 68, 0.15)',
    borderWidth: 1,
    borderColor: '#ef4444',
  },
  badgeText: {
    fontSize: 11,
    fontWeight: 'bold',
  },
  badgeTextAuthentic: {
    color: '#10b981',
  },
  badgeTextUnauthentic: {
    color: '#ef4444',
  },
  postText: {
    color: '#f1f5f9',
    fontSize: 15,
    lineHeight: 22,
    marginBottom: 12,
  },
  postImage: {
    width: '100%',
    height: width * 0.55,
    borderRadius: 12,
    marginBottom: 12,
    backgroundColor: '#0f172a',
  },
  cardFooter: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    borderTopWidth: 1,
    borderTopColor: '#334155',
    paddingTop: 12,
    marginTop: 4,
  },
  reactButton: {
    paddingVertical: 6,
    paddingHorizontal: 12,
    borderRadius: 14,
    borderWidth: 1,
    borderColor: '#475569',
    backgroundColor: 'transparent',
  },
  reactButtonActive: {
    backgroundColor: 'rgba(239, 68, 68, 0.15)',
    borderColor: '#ef4444',
  },
  reactButtonText: {
    color: '#94a3b8',
    fontSize: 13,
    fontWeight: 'bold',
  },
  reactButtonTextActive: {
    color: '#ef4444',
  },
  similarityScore: {
    color: '#6366f1',
    fontSize: 12,
    fontWeight: 'bold',
  },
  footerLoader: {
    marginVertical: 15,
    alignItems: 'center',
  },
  emptyContainer: {
    alignItems: 'center',
    justifyContent: 'center',
    paddingVertical: 60,
  },
  emptyTitle: {
    color: '#ffffff',
    fontSize: 18,
    fontWeight: 'bold',
    marginBottom: 8,
  },
  emptySubtitle: {
    color: '#64748b',
    fontSize: 14,
    textAlign: 'center',
  },
  errorBanner: {
    backgroundColor: 'rgba(239, 68, 68, 0.1)',
    marginHorizontal: 15,
    marginBottom: 10,
    padding: 12,
    borderRadius: 12,
    borderWidth: 1,
    borderColor: '#ef4444',
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
  },
  errorText: {
    color: '#fca5a5',
    fontSize: 13,
    flex: 1,
    marginRight: 10,
  },
  retryButton: {
    backgroundColor: '#ef4444',
    paddingHorizontal: 12,
    paddingVertical: 6,
    borderRadius: 6,
  },
  retryButtonText: {
    color: '#ffffff',
    fontSize: 12,
    fontWeight: 'bold',
  },
});
