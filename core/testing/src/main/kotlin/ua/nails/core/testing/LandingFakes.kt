package ua.nails.core.testing

import java.time.LocalDate
import java.time.OffsetDateTime
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import ua.nails.core.data.LandingRepository
import ua.nails.core.data.PhotoPreparer
import ua.nails.core.data.PreparedPhoto
import ua.nails.core.data.ProfileRepository
import ua.nails.core.data.StatsRepository
import ua.nails.core.data.VoicePreferencesRepository
import ua.nails.core.model.AccentPreset
import ua.nails.core.model.AddressPrecision
import ua.nails.core.model.AppointmentCounts
import ua.nails.core.model.AppointmentSource
import ua.nails.core.model.CancellationCounts
import ua.nails.core.model.ClientCounts
import ua.nails.core.model.CreditState
import ua.nails.core.model.CreditUsage
import ua.nails.core.model.Landing
import ua.nails.core.model.LandingBlock
import ua.nails.core.model.LandingContact
import ua.nails.core.model.LandingContactKind
import ua.nails.core.model.LandingDraft
import ua.nails.core.model.LandingPhoto
import ua.nails.core.model.LandingPhotoSlot
import ua.nails.core.model.LandingService
import ua.nails.core.model.MicPressMode
import ua.nails.core.model.Money
import ua.nails.core.model.PhotoStatus
import ua.nails.core.model.PhotoUpload
import ua.nails.core.model.PortfolioItem
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.SourceCount
import ua.nails.core.model.SpeechRecognition
import ua.nails.core.model.StatsSummary
import ua.nails.core.model.TenantContacts
import ua.nails.core.model.TenantMode
import ua.nails.core.model.TenantProfile
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.model.TopService
import ua.nails.core.model.VoicePreferences
import ua.nails.core.network.ApiError
import ua.nails.core.network.ApiResult

/** Profile, landing, portfolio and statistics as the demo account has them (plan 1.4.5). */
object TestLanding {
    fun profile(
        name: String = "Демо-майстер",
        city: String? = "Київ",
        address: String? = "вул. Хрещатик, 1",
        precision: AddressPrecision = AddressPrecision.Exact,
        contacts: TenantContacts = TenantContacts(phonePublic = "+380441234567", instagramUsername = "demo.nails", viberUrl = null),
        version: Long = 3,
    ) = TenantProfile("t1", "demo", name, TenantMode.Solo, city, address, precision, null, null, contacts, version)

    val presets = listOf(
        AccentPreset("violet", "#7b5bd6"),
        AccentPreset("pink", "#c2307a"),
        AccentPreset("teal", "#0e7c7b"),
        AccentPreset("blue", "#2a62b8"),
    )

    fun draft(
        accent: String = "violet",
        headline: String? = "Манікюр на Подолі",
        about: String? = null,
        contacts: List<LandingContact> = listOf(
            LandingContact(LandingContactKind.Phone, visible = true, filled = true),
            LandingContact(LandingContactKind.Address, visible = true, filled = true),
            LandingContact(LandingContactKind.Instagram, visible = true, filled = true),
            LandingContact(LandingContactKind.Telegram, visible = true, filled = false),
            LandingContact(LandingContactKind.Viber, visible = true, filled = false),
        ),
        services: List<LandingService> = listOf(
            LandingService("s1", "Манікюр із покриттям", visible = true),
            LandingService("s2", "Педикюр", visible = true),
            LandingService("s3", "Зняття покриття", visible = false),
        ),
        blocks: Map<LandingBlock, Boolean> = LandingBlock.entries.associateWith { true },
        indexable: Boolean = true,
    ) = LandingDraft(accent, headline, about, contacts, services, blocks, indexable)

    fun landing(
        draft: LandingDraft = draft(),
        hero: LandingPhoto? = null,
        avatar: LandingPhoto? = null,
        publishedAt: OffsetDateTime? = OffsetDateTime.parse("2026-12-06T21:09:38+02:00"),
        unpublished: Boolean = false,
        version: Long = 2,
    ) = Landing("https://example.ua/demo", draft, presets, hero, avatar, publishedAt, unpublished, version)

    fun readyPhoto(id: String = "p") = LandingPhoto(PhotoStatus.Ready, 800, 600, "https://example.ua/media/l/$id-800.webp", "https://example.ua/media/l/$id-320.webp")

    val processingPhoto = LandingPhoto(PhotoStatus.Processing, null, null, null, null)

    fun item(id: String, position: Int, caption: String? = null, status: PhotoStatus = PhotoStatus.Ready, version: Long = 1) = PortfolioItem(
        id = id,
        status = status,
        width = 800,
        height = 600,
        url = if (status == PhotoStatus.Ready) "https://example.ua/media/l/$id-800.webp" else null,
        thumbnailUrl = if (status == PhotoStatus.Ready) "https://example.ua/media/l/$id-320.webp" else null,
        caption = caption,
        staffId = null,
        serviceId = null,
        position = position,
        version = version,
    )

    fun stats(
        from: LocalDate = LocalDate.of(2026, 12, 1),
        to: LocalDate = LocalDate.of(2026, 12, 31),
        staffId: String? = null,
    ) = StatsSummary(
        from = from,
        to = to,
        staffId = staffId,
        appointments = AppointmentCounts(total = 22, pending = 1, confirmed = 15, completed = 3, cancelled = 2, declined = 0, noShow = 1),
        cancellations = CancellationCounts(total = 2, byClient = 1, byStaff = 1, byOther = 0),
        revenue = Money(217_500, "UAH"),
        averageCheck = Money(72_500, "UAH"),
        topServices = listOf(TopService("s1", "Манікюр із покриттям", ServiceKind.Main, 3), TopService("s4", "Френч", ServiceKind.Addon, 1)),
        sources = listOf(
            SourceCount(AppointmentSource.StaffApp, null, 12),
            SourceCount(AppointmentSource.Web, null, 4),
            SourceCount(AppointmentSource.Web, "qr", 3),
            SourceCount(AppointmentSource.Web, "link", 2),
            SourceCount(AppointmentSource.Web, "ig", 1),
        ),
        clients = ClientCounts(total = 12, new = 9, returning = 3),
    )

    val usage = CreditUsage(72, CreditState.Ok, LocalDate.of(2026, 12, 31), aiDailyLimitReached = false)
}

/** GET/PATCH /tenant in memory: a PATCH applies [TenantProfileChanges] and bumps the version unless [nextUpdate] is set. */
class FakeProfileRepository(var profile: TenantProfile = TestLanding.profile()) : ProfileRepository {
    var loadFailure: ApiError? = null
    var nextUpdate: ApiResult<TenantProfile>? = null
    val updates = mutableListOf<Pair<Long, TenantProfileChanges>>()
    var loads = 0

    override suspend fun profile(): ApiResult<TenantProfile> {
        loads++
        return loadFailure?.let { ApiResult.Failure(it) } ?: ApiResult.Success(profile)
    }

    override suspend fun update(version: Long, changes: TenantProfileChanges): ApiResult<TenantProfile> {
        updates += version to changes
        nextUpdate?.let {
            nextUpdate = null
            return it
        }
        val p = profile
        profile = p.copy(
            name = changes.name ?: p.name,
            slug = changes.slug ?: p.slug,
            city = changes.city?.let { it.value } ?: p.city,
            address = changes.address?.let { it.value } ?: p.address,
            addressPrecision = changes.addressPrecision ?: p.addressPrecision,
            mode = changes.mode ?: p.mode,
            contacts = p.contacts.copy(
                phonePublic = changes.phonePublic?.let { it.value } ?: p.contacts.phonePublic,
                instagramUsername = changes.instagramUsername?.let { it.value } ?: p.contacts.instagramUsername,
                viberUrl = changes.viberUrl?.let { it.value } ?: p.contacts.viberUrl,
            ),
            version = p.version + 1,
        )
        return ApiResult.Success(profile)
    }
}

/** The landing and its portfolio in memory; [failNext] fails the next call of any kind. */
class FakeLandingRepository(var landing: Landing = TestLanding.landing()) : LandingRepository {
    var portfolio = mutableListOf<PortfolioItem>()
    var failNext: ApiError? = null
    var loadFailure: ApiError? = null
    val saved = mutableListOf<ua.nails.core.model.LandingDraft>()
    var publishes = 0
    val photos = mutableListOf<Pair<LandingPhotoSlot, PhotoUpload>>()
    val removed = mutableListOf<LandingPhotoSlot>()
    val added = mutableListOf<Pair<PhotoUpload, String?>>()
    val captions = mutableListOf<Triple<String, Long, String?>>()
    val deleted = mutableListOf<String>()
    val orders = mutableListOf<List<String>>()
    var landingLoads = 0
    var portfolioLoads = 0

    /** When set, [addToPortfolio] waits for it (an upload in progress). */
    var pendingUpload: CompletableDeferred<Unit>? = null

    private fun <T> failOr(value: () -> T): ApiResult<T> {
        failNext?.let {
            failNext = null
            return ApiResult.Failure(it)
        }
        return ApiResult.Success(value())
    }

    override suspend fun landing(): ApiResult<Landing> {
        landingLoads++
        return loadFailure?.let { ApiResult.Failure(it) } ?: ApiResult.Success(landing)
    }

    override suspend fun save(draft: ua.nails.core.model.LandingDraft) = failOr {
        saved += draft
        landing = landing.copy(draft = draft, hasUnpublishedChanges = true, version = landing.version + 1)
        landing
    }

    override suspend fun publish() = failOr {
        publishes++
        landing = landing.copy(publishedAt = OffsetDateTime.parse("2026-12-07T10:00:00+02:00"), hasUnpublishedChanges = false)
        landing
    }

    override suspend fun setPhoto(slot: LandingPhotoSlot, photo: PhotoUpload) = failOr {
        photos += slot to photo
        landing = when (slot) {
            LandingPhotoSlot.Hero -> landing.copy(hero = TestLanding.processingPhoto)
            LandingPhotoSlot.Avatar -> landing.copy(avatar = TestLanding.processingPhoto)
        }
        landing
    }

    override suspend fun removePhoto(slot: LandingPhotoSlot) = failOr {
        removed += slot
        landing = when (slot) {
            LandingPhotoSlot.Hero -> landing.copy(hero = null)
            LandingPhotoSlot.Avatar -> landing.copy(avatar = null)
        }
        landing
    }

    override suspend fun portfolio(): ApiResult<List<PortfolioItem>> {
        portfolioLoads++
        return loadFailure?.let { ApiResult.Failure(it) } ?: ApiResult.Success(portfolio.toList())
    }

    override suspend fun addToPortfolio(photo: PhotoUpload, caption: String?): ApiResult<PortfolioItem> {
        pendingUpload?.await()
        return failOr {
            added += photo to caption
            val item = TestLanding.item("n${added.size}", portfolio.size, caption, PhotoStatus.Processing)
            portfolio += item
            item
        }
    }

    override suspend fun updateCaption(id: String, version: Long, caption: String?) = failOr {
        captions += Triple(id, version, caption)
        val index = portfolio.indexOfFirst { it.id == id }
        val updated = portfolio[index].copy(caption = caption, version = version + 1)
        portfolio[index] = updated
        updated
    }

    override suspend fun deleteFromPortfolio(id: String) = failOr {
        deleted += id
        portfolio.removeAll { it.id == id }
        Unit
    }

    override suspend fun reorderPortfolio(ids: List<String>) = failOr {
        orders += ids
        portfolio = ids.mapIndexed { index, id -> portfolio.first { it.id == id }.copy(position = index) }.toMutableList()
        portfolio.toList()
    }
}

/** Statistics by period in memory: [summaryFor] answers every call, [calls] records them. */
class FakeStatsRepository : StatsRepository {
    var summaryFor: (LocalDate, LocalDate, String?) -> ApiResult<StatsSummary> = { from, to, staff -> ApiResult.Success(TestLanding.stats(from, to, staff)) }
    var usageResult: ApiResult<CreditUsage> = ApiResult.Success(TestLanding.usage)
    val calls = mutableListOf<Triple<LocalDate, LocalDate, String?>>()
    var usageCalls = 0

    override suspend fun summary(from: LocalDate, to: LocalDate, staffId: String?): ApiResult<StatsSummary> {
        calls += Triple(from, to, staffId)
        return summaryFor(from, to, staffId)
    }

    override suspend fun usage(): ApiResult<CreditUsage> {
        usageCalls++
        return usageResult
    }
}

class FakeVoicePreferencesRepository(initial: VoicePreferences = VoicePreferences()) : VoicePreferencesRepository {
    val state = MutableStateFlow(initial)
    override val preferences: Flow<VoicePreferences> = state

    override suspend fun setRecognition(recognition: SpeechRecognition) {
        state.value = state.value.copy(recognition = recognition)
    }

    override suspend fun setPressMode(mode: MicPressMode) {
        state.value = state.value.copy(pressMode = mode)
    }
}

/** Every picked photo becomes [result]; [uris] records what was picked. */
class FakePhotoPreparer(var result: PreparedPhoto = PreparedPhoto.Ready(PhotoUpload(byteArrayOf(1, 2, 3), "image/jpeg", "photo.jpg"))) : PhotoPreparer {
    val uris = mutableListOf<String>()

    override suspend fun prepare(uri: String): PreparedPhoto {
        uris += uri
        return result
    }
}
