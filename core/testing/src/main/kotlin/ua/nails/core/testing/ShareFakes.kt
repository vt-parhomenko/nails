package ua.nails.core.testing

import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import ua.nails.core.data.ShareRepository
import ua.nails.core.model.InstagramShare
import ua.nails.core.model.TenantShare
import ua.nails.core.model.ViberShare
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

/**
 * «Поділитись» links in memory: [stored] is the kept copy, [server] what GET /tenant/share answers now; [failure]
 * makes the request fail (offline), [pending] holds the answer until completed.
 */
class FakeShareRepository(stored: TenantShare? = null) : ShareRepository {
    val stored = MutableStateFlow(stored)
    var server: TenantShare? = stored
    var failure: ApiError? = null
    var pending: CompletableDeferred<Unit>? = null
    var refreshCalls = 0

    override val share: Flow<TenantShare?> = this.stored

    override suspend fun refresh(): ApiResult<TenantShare> {
        refreshCalls++
        pending?.let {
            pending = null
            it.await()
        }
        failure?.let { return ApiResult.Failure(it) }
        val answer = server ?: return ApiResult.Failure(ApiError.Http(404, null))
        stored.value = answer
        return ApiResult.Success(answer)
    }
}

/** Links as the demo tenant of the local server gives them, with Instagram and Viber filled. */
object TestShare {
    val full = TenantShare(
        bookingUrl = "https://example.ua/demo/book?src=link",
        qrUrl = "https://example.ua/demo/book?src=qr",
        instagramBioUrl = "https://example.ua/demo/book?src=ig",
        landingUrl = "https://example.ua/demo",
        qrCaption = "Онлайн-запис · Демо Манікюр",
        telegram = null,
        instagram = InstagramShare("https://instagram.com/demo.nails", "demo.nails"),
        viber = ViberShare("viber://chat?number=%2B380671234567"),
    )

    val bare = full.copy(instagram = null, viber = null)
}
