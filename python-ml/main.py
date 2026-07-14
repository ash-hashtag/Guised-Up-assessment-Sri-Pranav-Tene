import os
import hashlib
import numpy as np
from fastapi import FastAPI, HTTPException
from pydantic import BaseModel

app = FastAPI(title="Guised Up ML Service", version="1.0.0")

# Request model
class EmbedRequest(BaseModel):
    text: str

# Response model
class EmbedResponse(BaseModel):
    embedding: list[float]
    method: str

# Global model container
model = None
model_loaded = False

try:
    print("Attempting to load sentence-transformers model (all-MiniLM-L6-v2)...")
    from sentence_transformers import SentenceTransformer
    # We set a local cache directory inside the app to persist the model if needed
    model = SentenceTransformer('all-MiniLM-L6-v2', cache_folder='./model_cache')
    model_loaded = True
    print("Successfully loaded sentence-transformers model.")
except Exception as e:
    print(f"Failed to load sentence-transformers model due to: {e}")
    print("Fallback deterministic vector generator will be used instead.")

def generate_fallback_embedding(text: str, dimensions: int = 384) -> list[float]:
    """
    Generates a deterministic vector of size `dimensions` based on the input text.
    The resulting vector is L2-normalized, so that cosine similarity works properly.
    """
    if not text:
        return [0.0] * dimensions

    # Initialize a random seed or state based on text hash
    hash_obj = hashlib.sha256(text.encode('utf-8'))
    seed = int(hash_obj.hexdigest()[:8], 16)
    rng = np.random.default_rng(seed)

    # Generate a baseline dense vector
    vector = rng.normal(loc=0.0, scale=1.0, size=dimensions)

    # Enhance similarity for shared words (bag of words effect)
    words = text.lower().split()
    for word in words:
        word_hash = hashlib.sha256(word.encode('utf-8'))
        word_seed = int(word_hash.hexdigest()[:8], 16)
        word_rng = np.random.default_rng(word_seed)
        # Add word-specific components to the vector
        vector += word_rng.normal(loc=0.0, scale=0.5, size=dimensions)

    # L2 normalize the vector
    norm = np.linalg.norm(vector)
    if norm > 0:
        vector = vector / norm

    return vector.tolist()

@app.post("/embed", response_model=EmbedResponse)
def get_embedding(req: EmbedRequest):
    if not req.text.strip():
        raise HTTPException(status_code=400, detail="Text cannot be empty.")

    try:
        if model_loaded and model is not None:
            # Generate actual sentence embeddings
            embedding = model.encode(req.text).tolist()
            return EmbedResponse(embedding=embedding, method="sentence-transformers (all-MiniLM-L6-v2)")
        else:
            # Generate fallback embedding
            embedding = generate_fallback_embedding(req.text)
            return EmbedResponse(embedding=embedding, method="fallback-deterministic-hash")
    except Exception as e:
        # Final safety check: if sentence-transformers fails at runtime, fallback
        try:
            print(f"Runtime error with sentence-transformers: {e}. Falling back...")
            embedding = generate_fallback_embedding(req.text)
            return EmbedResponse(embedding=embedding, method="fallback-deterministic-hash")
        except Exception as fallback_err:
            raise HTTPException(status_code=500, detail=f"Failed to generate embedding: {fallback_err}")

@app.get("/health")
def health_check():
    return {
        "status": "healthy",
        "model_loaded": model_loaded,
        "method": "sentence-transformers" if model_loaded else "fallback-deterministic-hash"
    }
