package ua.nails.core.data

import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import ua.nails.core.datastore.SessionStore
import ua.nails.core.network.AuthTokenProvider

/** Gives OkHttp the current token from the encrypted store and ends the session on 401. */
@Singleton
internal class SessionTokenProvider @Inject constructor(
    private val store: SessionStore,
    private val accountData: AccountDataCleaner,
    @ApplicationScope private val scope: CoroutineScope,
) : AuthTokenProvider {

    /**
     * Called on OkHttp threads, never on the main thread. DataStore keeps the decoded state in memory,
     * so after the first read this is cheap, and a token saved a moment ago (login → GET /me) is seen.
     */
    override fun currentToken(): String? = runBlocking { store.currentSession()?.token }

    override fun onUnauthorized(token: String) {
        scope.launch {
            // Only if this token was still the session: a late 401 of an old sign-in must not wipe a new one.
            if (store.clearIfToken(token)) accountData.clear()
        }
    }
}
