package ua.nails.core.network

/** Bridge between the HTTP client and the session storage (implemented in `:core:data`). */
interface AuthTokenProvider {
    /** Current Bearer token or null when signed out. Called on OkHttp threads. */
    fun currentToken(): String?

    /** The server rejected [token] with 401 (expired or revoked): the session must end. */
    fun onUnauthorized(token: String)
}
