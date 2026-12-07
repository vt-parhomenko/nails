package ua.nails.core.network

import java.io.IOException
import javax.inject.Inject
import javax.inject.Singleton
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.serialization.json.Json
import okhttp3.Interceptor
import okhttp3.Response

/**
 * What the HTTP layer learned about the server from the latest calls (architecture 7.1, 10.7). Every request goes
 * through [ServerStatusInterceptor], so screens do not report it themselves.
 */
interface ServerStatus {
    /**
     * False after a call could not reach the server: no connection, timeout, or Cloudflare could not reach the
     * origin (502, 504, 520–530). True again after any other answer, even an error.
     */
    val reachable: StateFlow<Boolean>

    /** Set once the server answered 426 `app_update_required`; the app then shows only "Оновіть застосунок". */
    val updateRequired: StateFlow<UpdateRequired?>

    /** Forgets a failure (e.g. the device got a network again): the next call decides. */
    fun assumeReachable()
}

/** [minAppVersion] is `min_app_version` of the 426 problem, if the server sent it. */
data class UpdateRequired(val minAppVersion: Int?)

@Singleton
internal class DefaultServerStatus @Inject constructor() : ServerStatus {
    private val _reachable = MutableStateFlow(true)
    private val _updateRequired = MutableStateFlow<UpdateRequired?>(null)
    override val reachable: StateFlow<Boolean> = _reachable.asStateFlow()
    override val updateRequired: StateFlow<UpdateRequired?> = _updateRequired.asStateFlow()

    override fun assumeReachable() {
        _reachable.value = true
    }

    fun onAnswer(status: Int, problem: () -> Problem?) {
        _reachable.value = status !in ORIGIN_UNREACHABLE
        if (status == 426) _updateRequired.value = UpdateRequired(problem()?.intExtension(MIN_APP_VERSION))
    }

    fun onNoAnswer() {
        _reachable.value = false
    }

    private companion object {
        const val MIN_APP_VERSION = "min_app_version"

        /** Bad gateway, gateway timeout and Cloudflare's "origin is down" family. */
        val ORIGIN_UNREACHABLE = setOf(502, 504) + (520..530)
    }
}

/** Outermost interceptor: records whether the server answered and whether it requires an update. */
internal class ServerStatusInterceptor(
    private val status: DefaultServerStatus,
    private val json: Json,
) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val response = try {
            chain.proceed(chain.request())
        } catch (e: IOException) {
            // A call cancelled by the app (screen closed) says nothing about the server.
            if (!chain.call().isCanceled()) status.onNoAnswer()
            throw e
        }
        status.onAnswer(response.code) {
            ErrorMapping.parseProblem(json, response.peekBody(MAX_PROBLEM_BYTES).string())
        }
        return response
    }

    private companion object {
        const val MAX_PROBLEM_BYTES = 16L * 1024
    }
}
