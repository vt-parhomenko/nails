package ua.nails.core.data

import java.time.LocalDate
import javax.inject.Inject
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import ua.nails.core.datastore.VoicePreferencesStore
import ua.nails.core.model.CreditUsage
import ua.nails.core.model.Landing
import ua.nails.core.model.LandingDraft
import ua.nails.core.model.LandingPhotoSlot
import ua.nails.core.model.MicPressMode
import ua.nails.core.model.PhotoUpload
import ua.nails.core.model.PortfolioItem
import ua.nails.core.model.SpeechRecognition
import ua.nails.core.model.StaffChanges
import ua.nails.core.model.StaffDetails
import ua.nails.core.model.StatsSummary
import ua.nails.core.model.TenantProfile
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.model.VoicePreferences
import ua.nails.core.network.ApiResult
import ua.nails.core.network.MasterNetworkDataSource

/**
 * The tenant profile online (architecture 7.15, 10.4): what the landing, the booking page and «Поділитись» show.
 * Changes are for the owner only (403 for a studio master); the server purges the public pages itself.
 */
interface ProfileRepository {
    suspend fun profile(): ApiResult<TenantProfile>

    /**
     * Only the given fields; [version] goes to `If-Match` (412 when changed meanwhile). A new name or mode also
     * refreshes the session profile (`GET /me`), so «Ще» shows it at once.
     */
    suspend fun update(version: Long, changes: TenantProfileChanges): ApiResult<TenantProfile>
}

internal class OnlineProfileRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
    private val sessions: SessionRepository,
) : ProfileRepository {
    override suspend fun profile(): ApiResult<TenantProfile> = network.tenantProfile()

    override suspend fun update(version: Long, changes: TenantProfileChanges): ApiResult<TenantProfile> {
        val result = network.updateTenantProfile(version, changes)
        if (result is ApiResult.Success && (changes.name != null || changes.mode != null)) sessions.refreshProfile()
        return result
    }
}

/**
 * Masters of the tenant online (architecture 7.21, 10.8): «Майстри» of the studio owner. A change also refreshes the
 * session profile (`GET /me`): the active masters are the chips of «Сьогодні» and the master field of the forms.
 */
interface StaffRepository {
    suspend fun staff(): ApiResult<List<StaffDetails>>

    /** Only the given fields; [version] goes to `If-Match` (412 when changed meanwhile). */
    suspend fun update(id: String, version: Long, changes: StaffChanges): ApiResult<StaffDetails>
}

internal class OnlineStaffRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
    private val sessions: SessionRepository,
) : StaffRepository {
    override suspend fun staff(): ApiResult<List<StaffDetails>> = network.staff()

    override suspend fun update(id: String, version: Long, changes: StaffChanges): ApiResult<StaffDetails> {
        val result = network.updateStaff(id, version, changes)
        if (result is ApiResult.Success) sessions.refreshProfile()
        return result
    }
}

/**
 * The landing and its portfolio online (architecture 7.23): the draft, photos, publication. Everybody reads, only the
 * owner changes. Photos are prepared on the device first ([PhotoPreparer]); after an upload a photo stays
 * `processing` for a few seconds and the screen re-reads it.
 */
interface LandingRepository {
    suspend fun landing(): ApiResult<Landing>

    /** The whole editable part of the draft; the page changes only on [publish]. */
    suspend fun save(draft: LandingDraft): ApiResult<Landing>

    suspend fun publish(): ApiResult<Landing>

    suspend fun setPhoto(slot: LandingPhotoSlot, photo: PhotoUpload): ApiResult<Landing>

    suspend fun removePhoto(slot: LandingPhotoSlot): ApiResult<Landing>

    suspend fun portfolio(): ApiResult<List<PortfolioItem>>

    suspend fun addToPortfolio(photo: PhotoUpload, caption: String?): ApiResult<PortfolioItem>

    /** [version] goes to `If-Match`; null or blank [caption] removes it. */
    suspend fun updateCaption(id: String, version: Long, caption: String?): ApiResult<PortfolioItem>

    suspend fun deleteFromPortfolio(id: String): ApiResult<Unit>

    /** Every photo exactly once, in the new order. */
    suspend fun reorderPortfolio(ids: List<String>): ApiResult<List<PortfolioItem>>
}

internal class OnlineLandingRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
) : LandingRepository {
    override suspend fun landing() = network.landing()

    override suspend fun save(draft: LandingDraft) = network.updateLanding(draft)

    override suspend fun publish() = network.publishLanding()

    override suspend fun setPhoto(slot: LandingPhotoSlot, photo: PhotoUpload) = network.setLandingPhoto(slot, photo)

    override suspend fun removePhoto(slot: LandingPhotoSlot) = network.removeLandingPhoto(slot)

    override suspend fun portfolio() = network.portfolio()

    override suspend fun addToPortfolio(photo: PhotoUpload, caption: String?) = network.addPortfolioItem(photo, caption)

    override suspend fun updateCaption(id: String, version: Long, caption: String?) = network.updatePortfolioCaption(id, version, caption)

    override suspend fun deleteFromPortfolio(id: String) = network.deletePortfolioItem(id)

    override suspend fun reorderPortfolio(ids: List<String>) = network.reorderPortfolio(ids)
}

/** Statistics and credits online (architecture 7.22, 8.11); nothing is cached. */
interface StatsRepository {
    /** [staffId] — one master (studio owner); null — the whole studio, or a studio master's own. */
    suspend fun summary(from: LocalDate, to: LocalDate, staffId: String?): ApiResult<StatsSummary>

    /** What is left of this month's credits for AI and SMS, in percent (plan 1.5.1). */
    suspend fun usage(): ApiResult<CreditUsage>
}

internal class OnlineStatsRepository @Inject constructor(
    private val network: MasterNetworkDataSource,
) : StatsRepository {
    override suspend fun summary(from: LocalDate, to: LocalDate, staffId: String?) = network.statsSummary(from, to, staffId)

    override suspend fun usage() = network.usage()
}

/**
 * Voice settings of this device (plan 1.4.5): server or Android speech recognition, hold or tap. A stub until the
 * voice layer (milestone 1.6) reads [preferences]; a device setting like the appearance, kept on sign-out.
 */
interface VoicePreferencesRepository {
    val preferences: Flow<VoicePreferences>

    suspend fun setRecognition(recognition: SpeechRecognition)

    suspend fun setPressMode(mode: MicPressMode)
}

internal class DeviceVoicePreferencesRepository @Inject constructor(
    private val store: VoicePreferencesStore,
) : VoicePreferencesRepository {
    override val preferences: Flow<VoicePreferences> = store.preferences
        .map { VoicePreferences(SpeechRecognition.fromKey(it.recognition), MicPressMode.fromKey(it.pressMode)) }
        .distinctUntilChanged()

    override suspend fun setRecognition(recognition: SpeechRecognition) = store.update { it.copy(recognition = recognition.key) }

    override suspend fun setPressMode(mode: MicPressMode) = store.update { it.copy(pressMode = mode.key) }
}
