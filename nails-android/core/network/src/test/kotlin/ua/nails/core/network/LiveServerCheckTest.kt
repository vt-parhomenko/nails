package ua.nails.core.network

import java.time.DayOfWeek
import java.time.LocalDate
import java.time.LocalTime
import java.time.OffsetDateTime
import java.time.ZoneId
import java.util.UUID
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.test.runTest
import kotlinx.coroutines.withTimeout
import kotlinx.coroutines.withTimeoutOrNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.put
import kotlinx.serialization.json.putJsonObject
import okhttp3.HttpUrl.Companion.toHttpUrl
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Test
import ua.nails.core.model.AddressPrecision
import ua.nails.core.model.Patch
import ua.nails.core.model.PhotoStatus
import ua.nails.core.model.PhotoUpload
import ua.nails.core.model.PortfolioItem
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.model.TenantMode
import ua.nails.core.model.StaffChanges
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.CancelReason
import ua.nails.core.model.ClientChanges
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.DayMinute
import ua.nails.core.model.ExceptionMode
import ua.nails.core.model.RuleOverrides
import ua.nails.core.model.ScheduleExceptionDraft
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.ServiceChanges
import ua.nails.core.model.NewAppointment
import ua.nails.core.model.NewClient
import ua.nails.core.model.Reschedule
import ua.nails.core.model.ServiceKind

/**
 * Every action of the appointment details and the form against a real server (plan 1.4.2: "всі дії з деталей запису
 * працюють проти staging, а конфлікт слоту показує альтернативи"). Skipped unless `NAILS_LIVE_API` is set; there is
 * no staging yet, so it runs against a local dev stack with the demo account (README «Перевірка проти сервера»):
 *
 *     NAILS_LIVE_API=http://localhost:8091/ ./gradlew :core:network:testDebugUnitTest --tests '*LiveServerCheckTest' --rerun
 *
 * It books on a free weekday two to four weeks ahead (and two days in the past), switches the tenant's confirmation
 * mode to manual for a moment to get pending web bookings, and puts it back. Only for a dev or staging tenant.
 */
class LiveServerCheckTest {
    private val baseUrl = System.getenv("NAILS_LIVE_API")
    private val phone = System.getenv("NAILS_LIVE_PHONE") ?: "+380501234567"
    private val code = System.getenv("NAILS_LIVE_CODE") ?: "000000"
    private val slug = System.getenv("NAILS_LIVE_SLUG") ?: "demo"
    private val json = NetworkJson
    private val plain = OkHttpClient()

    private val tokens = object : AuthTokenProvider {
        @Volatile var token: String? = null

        override fun currentToken(): String? = token

        override fun onUnauthorized(token: String) = Unit
    }

    private lateinit var api: MasterNetworkDataSource

    private fun <T> ApiResult<T>.ok(what: String): T = when (this) {
        is ApiResult.Success -> value
        is ApiResult.Failure -> throw AssertionError("$what failed: ${error.problemCode} ${error.problem}", error)
    }

    private fun ApiResult<*>.failure(what: String): ApiError =
        (this as? ApiResult.Failure)?.error ?: throw AssertionError("$what should fail: $this")

    @Test
    fun everyAppointmentActionWorksAgainstTheServer() = runTest {
        assumeTrue("NAILS_LIVE_API is not set", baseUrl != null)
        val config = NetworkConfig(baseUrl!!, appVersionCode = 1)
        api = RetrofitMasterNetworkDataSource(createMasterApi(config, createOkHttpClient(config, tokens, extraInterceptors = emptyList())), json)

        tokens.token = api.issueToken(phone, code, "live-check-${UUID.randomUUID()}", "LiveServerCheckTest").ok("sign-in").token
        val me = api.me().ok("me")
        val zone = me.timeZone
        val service = api.services().ok("services").first { it.isActive && it.kind == ServiceKind.Main }
        val today = LocalDate.now(zone)

        // A weekday 2–4 weeks ahead with at least two free windows two hours apart.
        val (day, first, second) = (14L..28L).map { today.plusDays(it) }
            .filter { it.dayOfWeek != DayOfWeek.SATURDAY && it.dayOfWeek != DayOfWeek.SUNDAY }
            .firstNotNullOf { date ->
                val slots = api.staffAvailability(service.id, emptyList(), null, date, date).ok("availability").days.single().slots
                val a = slots.firstOrNull() ?: return@firstNotNullOf null
                val b = slots.firstOrNull { !it.start.isBefore(a.start.plusHours(2)) } ?: return@firstNotNullOf null
                Triple(date, a.start, b.start)
            }

        // Booking with an idempotency key; the same request again is a replay, not a second appointment.
        val key = UUID.randomUUID().toString()
        val request = NewAppointment(ClientChoice.New("Перевірка Застосунку", null), service.id, emptyList(), null, first, false, true, "Перевірка 1.4.2")
        val booked = api.createAppointment(request, key).ok("book")
        assertEquals(AppointmentStatus.Confirmed, booked.status)
        assertEquals(first.toInstant(), booked.startsAt.toInstant())
        assertEquals(booked.id, api.createAppointment(request, key).ok("replay").id)

        // Taken time: 409 with alternatives.
        val taken = api.createAppointment(request.copy(client = ClientChoice.New("Інша Клієнтка", null)), UUID.randomUUID().toString())
            .failure("double booking")
        assertEquals(ProblemCode.SLOT_TAKEN, taken.problemCode)
        assertTrue("alternatives offered", taken.slotAlternatives.isNotEmpty())

        // Outside the working hours: asked first, booked after the confirmation.
        val evening = day.atTime(LocalTime.of(21, 30)).atZone(zone).toOffsetDateTime()
        val late = request.copy(client = ClientChoice.New("Вечірня Клієнтка", null), start = evening, staffNote = null)
        assertEquals(
            ProblemCode.OUTSIDE_HOURS_CONFIRMATION_REQUIRED,
            api.createAppointment(late, UUID.randomUUID().toString()).failure("outside hours").problemCode,
        )
        val lateBooked = api.createAppointment(late.copy(outsideHours = true), UUID.randomUUID().toString()).ok("outside hours confirmed")
        assertTrue(lateBooked.outsideHours)

        // Details, reschedule, stale version, note.
        val details = api.appointment(booked.id).ok("details")
        assertEquals("Перевірка 1.4.2", details.staffNote)
        // The reschedule form asks for the windows without the appointment itself: its own time is free for it.
        val withIt = api.staffAvailability(service.id, emptyList(), null, day, day).ok("windows").days.single().slots.map { it.start.toInstant() }
        val withoutIt = api.staffAvailability(service.id, emptyList(), null, day, day, excludeAppointmentId = booked.id).ok("windows without it")
            .days.single().slots.map { it.start.toInstant() }
        assertFalse("its own time is busy for another appointment", first.toInstant() in withIt)
        assertTrue("its own time is free when it is rescheduled", first.toInstant() in withoutIt)
        val moved = api.reschedule(booked.id, Reschedule(second, null, null, emptyList(), false, true), details.version).ok("reschedule")
        assertEquals(second.toInstant(), moved.startsAt.toInstant())
        assertEquals(
            ProblemCode.VERSION_MISMATCH,
            api.appointmentAction(booked.id, AppointmentAction.Cancel(CancelReason.Other, false), details.version).failure("stale").problemCode,
        )
        val noted = api.updateStaffNote(booked.id, moved.version!!, "Нова нотатка").ok("note")
        assertEquals("Нова нотатка", noted.staffNote)
        val unnoted = api.updateStaffNote(booked.id, noted.version!!, null).ok("note removal")
        assertNull(unnoted.staffNote)

        // Not started yet: no "не прийшов"; cancel; nothing after cancel.
        val early = api.appointmentAction(lateBooked.id, AppointmentAction.NoShow, lateBooked.version).failure("no-show before start")
        assertEquals(ProblemCode.INVALID_STATUS_TRANSITION, early.problemCode)
        assertEquals("confirmed", early.problem?.stringExtension("appointment_status"))
        val cancelled = api.appointmentAction(booked.id, AppointmentAction.Cancel(CancelReason.MasterUnavailable, true), unnoted.version).ok("cancel")
        assertEquals(AppointmentStatus.Cancelled, cancelled.status)
        assertEquals("master_unavailable", cancelled.cancelReason)
        assertEquals("staff", cancelled.cancelledBy)
        assertEquals(
            ProblemCode.INVALID_STATUS_TRANSITION,
            api.appointmentAction(booked.id, AppointmentAction.Confirm(true), cancelled.version).failure("after cancel").problemCode,
        )
        api.appointmentAction(lateBooked.id, AppointmentAction.Cancel(CancelReason.Other, false), null).ok("cancel the evening one")

        // A visit that already happened: done with the paid amount, the amount corrected; another one — no-show.
        val past = pastVisit(service.id, today.minusDays(2), zone, "Минула Клієнтка")
        val completed = api.appointmentAction(past.id, AppointmentAction.Complete(70_000), past.version).ok("complete")
        assertEquals(AppointmentStatus.Completed, completed.status)
        assertEquals(70_000L, completed.finalPrice?.amountMinor)
        assertEquals(72_500L, api.updateFinalPrice(past.id, completed.version!!, 72_500).ok("paid amount").finalPrice?.amountMinor)
        val missed = pastVisit(service.id, today.minusDays(2), zone, "Неявка Клієнтка", hour = 16)
        assertEquals(AppointmentStatus.NoShow, api.appointmentAction(missed.id, AppointmentAction.NoShow, missed.version).ok("no-show").status)

        // Pending web bookings: confirm one, decline another.
        val webDay = generateSequence(day.plusDays(1)) { it.plusDays(1) }
            .first { it.dayOfWeek != DayOfWeek.SATURDAY && it.dayOfWeek != DayOfWeek.SUNDAY }
        withManualConfirmation {
            val pendingA = publicBooking(service.id, webDay, zone, "Онлайн Перша")
            val pendingB = publicBooking(service.id, webDay, zone, "Онлайн Друга")
            val a = api.appointment(pendingA).ok("pending details")
            assertEquals(AppointmentStatus.Pending, a.status)
            assertEquals(AppointmentStatus.Confirmed, api.appointmentAction(pendingA, AppointmentAction.Confirm(true), a.version).ok("confirm").status)
            assertEquals(AppointmentStatus.Declined, api.appointmentAction(pendingB, AppointmentAction.Decline(true), null).ok("decline").status)
            val pendingLeft = api.appointments(today, today.plusDays(60), setOf(AppointmentStatus.Pending)).ok("pending list")
            assertTrue(pendingLeft.none { it.id == pendingA || it.id == pendingB })
        }
        api.logout()
    }

    /**
     * «Режим роботи» and «Майстри» against a real server (ТЗ «соло майстер / салон», architecture 10.8; acceptance of
     * milestone 1.4): the solo demo tenant becomes a studio and `GET /me` follows, its master is changed with `If-Match`
     * (412 on a stale version, 422 for switching yourself off), and it goes back to solo. With `NAILS_LIVE_STUDIO_PHONE` /
     * `NAILS_LIVE_STUDIO_CODE` (the demo studio; a login code of its own — the one of `NAILS_LIVE_CODE_B` is spent by the
     * realtime check) it also checks that a studio of two active masters can't become solo.
     */
    @Test
    fun theModeAndTheMastersWorkAgainstTheServer() = runTest {
        assumeTrue("NAILS_LIVE_API is not set", baseUrl != null)
        val config = NetworkConfig(baseUrl!!, appVersionCode = 1)
        api = RetrofitMasterNetworkDataSource(createMasterApi(config, createOkHttpClient(config, tokens, extraInterceptors = emptyList())), json)
        tokens.token = api.issueToken(phone, code, "live-check-${UUID.randomUUID()}", "LiveServerCheckTest").ok("sign-in").token
        val me = api.me().ok("me")
        assumeTrue("the demo account is solo", me.tenantMode == TenantMode.Solo)

        val profile = api.tenantProfile().ok("profile")
        val studio = api.updateTenantProfile(profile.version, TenantProfileChanges(mode = TenantMode.Studio)).ok("to studio")
        assertEquals(TenantMode.Studio, studio.mode)
        assertEquals("GET /me follows the mode", TenantMode.Studio, api.me().ok("me as studio").tenantMode)
        try {
            val own = api.staff().ok("masters").single { it.id == me.staffId }
            assertTrue(own.isActive && own.hasAccount)
            val changed = api.updateStaff(own.id, own.version, StaffChanges(color = Patch("#2a62b8"), bio = Patch("Перевірка 1.4.5"))).ok("change the master")
            assertEquals("#2a62b8", changed.color)
            assertEquals("Перевірка 1.4.5", changed.bio)
            assertEquals(own.version + 1, changed.version)
            assertEquals(
                ProblemCode.VERSION_MISMATCH,
                api.updateStaff(own.id, own.version, StaffChanges(position = 3)).failure("stale master").problemCode,
            )
            val self = api.updateStaff(own.id, changed.version, StaffChanges(isActive = false)).failure("switch yourself off")
            assertEquals(ProblemCode.VALIDATION_FAILED, self.problemCode)
            assertNotNull(self.problem?.fieldErrors?.get("is_active"))
            api.updateStaff(own.id, changed.version, StaffChanges(color = Patch(own.color), bio = Patch(own.bio))).ok("put the master back")
        } finally {
            val now = api.tenantProfile().ok("profile again")
            assertEquals(TenantMode.Solo, api.updateTenantProfile(now.version, TenantProfileChanges(mode = TenantMode.Solo)).ok("back to solo").mode)
        }
        assertEquals(TenantMode.Solo, api.me().ok("me as solo").tenantMode)
        api.logout()

        val studioPhone = System.getenv("NAILS_LIVE_STUDIO_PHONE")
        val studioCode = System.getenv("NAILS_LIVE_STUDIO_CODE")
        if (studioPhone != null && studioCode != null) {
            tokens.token = api.issueToken(studioPhone, studioCode, "live-check-${UUID.randomUUID()}", "LiveServerCheckTest").ok("studio sign-in").token
            assertTrue("two active masters", api.staff().ok("studio masters").count { it.isActive } >= 2)
            val studioProfile = api.tenantProfile().ok("studio profile")
            val solo = api.updateTenantProfile(studioProfile.version, TenantProfileChanges(mode = TenantMode.Solo)).failure("studio to solo")
            assertNotNull(solo.problem?.fieldErrors?.get("mode"))
            api.logout()
        }
    }

    /**
     * Clients against a real server (plan 1.4.3: "пошук «Лєна» знаходить Олену, а блокування з застосунку впливає на
     * сторінку запису"): search, card, edit with `If-Match`, the blacklist seen by the public booking, history,
     * merge and its undo. Uses the demo client «Олена Демо» and creates its own clients with random phones.
     */
    @Test
    fun clientsWorkAgainstTheServerAndTheBlacklistStopsThePublicBooking() = runTest {
        assumeTrue("NAILS_LIVE_API is not set", baseUrl != null)
        val config = NetworkConfig(baseUrl!!, appVersionCode = 1)
        api = RetrofitMasterNetworkDataSource(createMasterApi(config, createOkHttpClient(config, tokens, extraInterceptors = emptyList())), json)
        tokens.token = api.issueToken(phone, code, "live-check-${UUID.randomUUID()}", "LiveServerCheckTest").ok("sign-in").token
        val zone = api.me().ok("me").timeZone
        val service = api.services().ok("services").first { it.isActive && it.kind == ServiceKind.Main }

        // "Лєна" finds Олена: the everyday form with «є» goes to the server as typed.
        val lena = api.clients("Лєна", blockedOnly = false, cursor = null, pageSize = 50).ok("search Лєна").items
        assertTrue("Лєна → ${lena.map { it.displayName }}", lena.any { it.displayName.startsWith("Олена") })
        assertNull("a search has one page", api.clients("Лєна", false, null, 50).ok("search again").nextCursor)

        // A new client, the card, an edit with the card's version; the same version again is stale.
        val clientPhone = "+38067" + (1_000_000..9_999_999).random()
        val created = api.createClient(NewClient("Перевірка Клієнтів", clientPhone, null)).ok("create")
        assertEquals(clientPhone, created.phone)
        val taken = api.createClient(NewClient("Інша Людина", clientPhone, null)).failure("same phone")
        assertTrue("phone taken: ${taken.problem}", taken.problem?.fieldErrors?.containsKey("phone") == true)
        val edited = api.updateClient(created.id, created.version, ClientChanges(notes = "Перевірка 1.4.3")).ok("edit")
        assertEquals("Перевірка 1.4.3", edited.notes)
        assertEquals(
            ProblemCode.VERSION_MISMATCH,
            api.updateClient(created.id, created.version, ClientChanges(notes = "Стара")).failure("stale edit").problemCode,
        )

        // The blacklist from the app stops the booking page for this phone; after unblocking it books again.
        val day = (15L..45L).map { LocalDate.now(zone).plusDays(it) }
            .filter { it.dayOfWeek != DayOfWeek.SATURDAY && it.dayOfWeek != DayOfWeek.SUNDAY }
            .first { publicSlots(service.id, it).isNotEmpty() }
        val blocked = api.blockClient(created.id, "Перевірка чорного списку").ok("block")
        assertTrue(blocked.isBlocked)
        assertTrue(api.clients(null, blockedOnly = true, cursor = null, pageSize = 100).ok("blacklist").items.any { it.id == created.id })
        val (refusedStatus, refused) = publicBookingAttempt(service.id, day, "Перевірка Клієнтів", clientPhone)
        assertEquals("blocked client on the booking page: $refused", 422, refusedStatus)
        assertEquals(ProblemCode.CONTACT_MASTER, refused["code"]?.jsonPrimitive?.content)
        assertTrue(api.clientHistory(created.id, null, 20).ok("history while blocked").items.isEmpty())

        assertTrue(!api.unblockClient(created.id).ok("unblock").isBlocked)
        val (bookedStatus, booked) = publicBookingAttempt(service.id, day, "Перевірка Клієнтів", clientPhone)
        assertEquals("unblocked client books again: $booked", 201, bookedStatus)
        val history = api.clientHistory(created.id, null, 20).ok("history").items
        assertEquals("the web booking is in the client's history", 1, history.size)
        api.appointmentAction(history.single().id, AppointmentAction.Cancel(CancelReason.Other, false), null).ok("cancel the web booking")

        // Merge another client into this one and undo it; a second undo is refused with errors.merge.
        val other = api.createClient(NewClient("Перевірка Склейки", null, "Нотатка іншого")).ok("second client")
        val merge = api.mergeClients(other.id, created.id).ok("merge")
        assertEquals(created.id, merge.intoClientId)
        assertTrue(merge.intoClient.notes.orEmpty().contains("Нотатка іншого"))
        assertEquals("the merged card is gone", 404, (api.client(other.id).failure("merged card") as ApiError.Http).status)
        val reverted = api.revertClientMerge(merge.id).ok("revert")
        assertTrue(reverted.revertedAt != null)
        assertEquals("Нотатка іншого", api.client(other.id).ok("card back").notes)
        val again = api.revertClientMerge(merge.id).failure("second revert")
        assertTrue("errors.merge: ${again.problem}", again.problem?.fieldErrors?.containsKey("merge") == true)

        api.logout()
    }

    /**
     * Plan 1.4.4: "зміни на телефоні одразу змінюють вікна на сторінці запису (кеш доступності інвалідовано)". Every
     * change goes through the app's network layer; the booking page's own API (`/api/public/v1/{slug}/availability`)
     * is read before it (so the server's availability cache holds the old answer, TTL 5 min) and right after it.
     * Everything is put back at the end.
     */
    @Test
    fun scheduleServicesAndRulesChangeTheBookingPageAtOnce() = runTest {
        assumeTrue("NAILS_LIVE_API is not set", baseUrl != null)
        val config = NetworkConfig(baseUrl!!, appVersionCode = 1)
        api = RetrofitMasterNetworkDataSource(createMasterApi(config, createOkHttpClient(config, tokens, extraInterceptors = emptyList())), json)
        tokens.token = api.issueToken(phone, code, "live-check-${UUID.randomUUID()}", "LiveServerCheckTest").ok("sign-in").token
        val me = api.me().ok("me")
        val staffId = requireNotNull(me.staffId) { "the demo owner works too" }
        val zone = me.timeZone
        val service = api.services().ok("services").first { it.isActive && it.isBookableOnline && it.kind == ServiceKind.Main }
        val today = LocalDate.now(zone)
        val rules = api.bookingRules().ok("rules")
        val day = (15L..45L).map { today.plusDays(it) }
            .filter { it.dayOfWeek != DayOfWeek.SATURDAY && it.dayOfWeek != DayOfWeek.SUNDAY }
            .first { date -> publicSlots(service.id, date).size >= 2 && api.appointments(date, date).ok("day").isEmpty() }
        val before = publicSlots(service.id, day)

        // A day off from the phone: the page has no windows that day at once; deleting it brings them back.
        val dayOff = api.createScheduleException(staffId, ScheduleExceptionDraft(day, day, ExceptionMode.DayOff, "Перевірка 1.4.4", emptyList()))
            .ok("day off")
        assertEquals("day off on the booking page", emptyList<String>(), publicSlots(service.id, day))
        api.deleteScheduleException(staffId, dayOff.id).ok("delete the day off")
        assertEquals(before, publicSlots(service.id, day))

        // Other hours that day: only windows inside 10:00–12:30.
        val hours = api.createScheduleException(
            staffId,
            ScheduleExceptionDraft(day, day, ExceptionMode.Replace, null, listOf(ScheduleInterval(null, DayMinute.of(10), DayMinute.of(12, 30)))),
        ).ok("other hours")
        try {
            val inside = publicSlots(service.id, day)
            assertTrue("windows inside the new hours: $inside", inside.isNotEmpty() && inside.all { start -> start.localTime(zone) in LocalTime.of(10, 0)..LocalTime.of(12, 30) })
            // The same exception edited with its version: a day off.
            api.updateScheduleException(staffId, hours.id, hours.version, ScheduleExceptionDraft(day, day, ExceptionMode.DayOff, null, emptyList()))
                .ok("edit the exception")
            assertEquals(emptyList<String>(), publicSlots(service.id, day))
        } finally {
            api.deleteScheduleException(staffId, hours.id).ok("delete other hours")
        }
        assertEquals(before, publicSlots(service.id, day))

        // A new weekly template from that day with the day off; then the old one again from the same day.
        val templates = api.scheduleTemplates(staffId).ok("templates")
        val inForce = templates.first { it.isInForceOn(day) }
        try {
            api.setScheduleTemplate(staffId, day, inForce.intervals.filter { it.weekday != day.dayOfWeek }).ok("template without that weekday")
            assertEquals("the weekly template reaches the page", emptyList<String>(), publicSlots(service.id, day))
        } finally {
            api.setScheduleTemplate(staffId, day, inForce.intervals).ok("template back")
        }
        assertEquals(before, publicSlots(service.id, day))

        // The service: a longer duration changes the windows; not bookable online — the page refuses it.
        try {
            api.updateService(service.id, service.version, ServiceChanges(durationMin = service.durationMin + 120)).ok("longer service")
            assertTrue("windows of a longer service differ", publicSlots(service.id, day) != before)
            val offline = api.service(service.id).ok("service")
            api.updateService(service.id, offline.version, ServiceChanges(isBookableOnline = false)).ok("not online")
            assertEquals("the page does not offer it", 422, publicSlotsStatus(service.id, day))
        } finally {
            val now = api.service(service.id).ok("service again")
            api.updateService(service.id, now.version, ServiceChanges(durationMin = service.durationMin, isBookableOnline = true)).ok("service back")
        }
        assertEquals(before, publicSlots(service.id, day))

        // General rules: another compaction (all windows vs. a few) shows at once.
        val other = rules.copy(compactionEnabled = !rules.compactionEnabled, compactionSlots = 2, slotStepMinutes = 30)
        try {
            api.setBookingRules(other).ok("other rules")
            assertTrue("windows with other rules differ", publicSlots(service.id, day) != before)
        } finally {
            api.setBookingRules(rules).ok("rules back")
        }
        assertEquals(before, publicSlots(service.id, day))

        // A period with other rules on that day only.
        val period = api.createBookingRulesPeriod(day, day, RuleOverrides(compactionEnabled = !rules.compactionEnabled, compactionSlots = 2, slotStepMinutes = 30))
            .ok("period")
        try {
            assertTrue("the period changes its day", publicSlots(service.id, day) != before)
            val next = generateSequence(day.plusDays(1)) { it.plusDays(1) }
                .first { it.dayOfWeek != DayOfWeek.SATURDAY && it.dayOfWeek != DayOfWeek.SUNDAY }
            val nextSlots = publicSlots(service.id, next)
            api.updateBookingRulesPeriod(period.id, period.version, day, next, period.rules).ok("longer period")
            assertTrue("and the next day once it covers it", publicSlots(service.id, next) != nextSlots || nextSlots.isEmpty())
        } finally {
            api.deleteBookingRulesPeriod(period.id).ok("delete the period")
        }
        assertEquals(before, publicSlots(service.id, day))
        api.logout()
    }

    /**
     * Plan 1.4.10: every link of «Поділитись» opens the booking page, and a booking made through it is counted in the
     * source statistics under its own label (`qr`, `link`, `ig`). That the QR picture decodes back into `qr_url` is
     * checked by `QrCodesTest` (`:feature:settings`); here the chain goes on from `qr_url`.
     */
    @Test
    fun shareLinksOpenTheBookingPageAndCountTheirSource() = runTest {
        assumeTrue("NAILS_LIVE_API is not set", baseUrl != null)
        val config = NetworkConfig(baseUrl!!, appVersionCode = 1)
        api = RetrofitMasterNetworkDataSource(createMasterApi(config, createOkHttpClient(config, tokens, extraInterceptors = emptyList())), json)
        tokens.token = api.issueToken(phone, code, "live-check-${UUID.randomUUID()}", "LiveServerCheckTest").ok("sign-in").token
        val zone = api.me().ok("me").timeZone
        val share = api.tenantShare().ok("share")
        val service = api.services().ok("services").first { it.isActive && it.kind == ServiceKind.Main && it.isBookableOnline }
        val day = (21L..35L).map { LocalDate.now(zone).plusDays(it) }
            .first { it.dayOfWeek != DayOfWeek.SATURDAY && it.dayOfWeek != DayOfWeek.SUNDAY && publicSlots(service.id, it).size >= 3 }

        fun counted(label: String): Int {
            val (status, stats) = call(Request.Builder().url("${baseUrl}api/v1/stats/summary?from=$day&to=$day").authorized().build())
            assertEquals("stats: $stats", 200, status)
            return stats["data"]!!.jsonObject["sources"]!!.jsonArray
                .filter { it.jsonObject["referral_src"]?.jsonPrimitive?.contentOrNull == label }
                .sumOf { it.jsonObject["appointments"]!!.jsonPrimitive.content.toInt() }
        }

        for ((url, label) in listOf(share.qrUrl to "qr", share.bookingUrl to "link", share.instagramBioUrl to "ig")) {
            // The page itself, as a phone camera or a messenger opens it (the public base of this stack is the API host).
            val page = baseUrl!!.toHttpUrl().newBuilder().encodedPath(url.toHttpUrl().encodedPath).encodedQuery(url.toHttpUrl().encodedQuery).build()
            val (status, _) = callRaw(Request.Builder().url(page).header("Accept", "text/html").build())
            assertEquals("booking page $page", 200, status)
            assertEquals(label, page.queryParameter("src"))

            // The booking page sends the `src` of its address with the booking (resources/js/booking/main.tsx).
            val before = counted(label)
            val (booked, answer) = publicBookingAttempt(service.id, day, "Поділитись $label", "+38067" + (1_000_000..9_999_999).random(), src = page.queryParameter("src"))
            assertEquals("public booking via $label: $answer", 201, booked)
            assertEquals("statistics count it as $label", before + 1, counted(label))
        }
        api.logout()
    }

    /**
     * Plan 1.4.5: «зміна адреси чи контактів у профілі видна на лендінгу після purge». The app's network layer changes
     * the profile (`PATCH /tenant`) and the landing (`PUT`, publish, a portfolio photo), and the public page
     * `/{slug}` shows it. A local stack has no edge cache (`NullEdgeCache` only logs the purge), so the page is read
     * right after the change; on the server Cloudflare's copy is purged by the same event. Everything is put back.
     */
    @Test
    fun profileAndLandingChangesShowOnThePublicPage() = runBlocking<Unit> {
        assumeTrue("NAILS_LIVE_API is not set", baseUrl != null)
        val config = NetworkConfig(baseUrl!!, appVersionCode = 1)
        api = RetrofitMasterNetworkDataSource(createMasterApi(config, createOkHttpClient(config, tokens, extraInterceptors = emptyList())), json)
        tokens.token = api.issueToken(phone, code, "live-check-${UUID.randomUUID()}", "LiveServerCheckTest").ok("sign-in").token
        val original = api.tenantProfile().ok("profile")
        val originalDraft = api.landing().ok("landing").draft
        fun page(): String {
            val (status, html) = callRaw(Request.Builder().url("${baseUrl}${original.slug}").header("Accept", "text/html").build())
            assertEquals("landing page", 200, status)
            return html
        }

        try {
            // Address and contacts: shown on the page at once.
            val exact = api.updateTenantProfile(
                original.version,
                TenantProfileChanges(
                    city = Patch("Київ"),
                    address = Patch("вул. Перевірочна, 145"),
                    addressPrecision = AddressPrecision.Exact,
                    phonePublic = Patch("0441450145"),
                    instagramUsername = Patch("@Live.Check.Nails"),
                ),
            ).ok("profile with address and contacts")
            assertEquals("live.check.nails", exact.contacts.instagramUsername)
            assertEquals("+380441450145", exact.contacts.phonePublic)
            page().let { html ->
                assertTrue("the street is on the page", html.contains("вул. Перевірочна, 145"))
                assertTrue("Instagram is on the page", html.contains("live.check.nails"))
                assertTrue("the phone is on the page", html.contains("+380441450145") || html.contains("044 145 01 45"))
            }

            // «Лише місто»: the street disappears from the page.
            val district = api.updateTenantProfile(exact.version, TenantProfileChanges(addressPrecision = AddressPrecision.District)).ok("district")
            page().let { html ->
                assertFalse("no street with «лише місто»", html.contains("вул. Перевірочна, 145"))
                assertTrue(html.contains("Точну адресу майстер повідомить після запису"))
            }
            // A stale version is refused.
            assertEquals(ProblemCode.VERSION_MISMATCH, api.updateTenantProfile(exact.version, TenantProfileChanges(city = Patch("Львів"))).failure("stale").problemCode)

            // The landing: a saved draft is not on the page until published.
            val headline = "Перевірка лендінгу 145"
            val saved = api.updateLanding(originalDraft.copy(headline = headline, accentColor = "teal")).ok("draft")
            assertTrue(saved.hasUnpublishedChanges)
            assertFalse("a draft is not the page", page().contains(headline))
            val published = api.publishLanding().ok("publish")
            assertFalse(published.hasUnpublishedChanges)
            assertTrue("published — on the page", page().contains(headline))

            // A portfolio photo (what the app sends: JPEG) is processed and appears on the page without publishing.
            val photo = api.addPortfolioItem(PhotoUpload(jpeg(800, 600), "image/jpeg", "photo.jpg"), "Перевірка портфоліо").ok("portfolio photo")
            assertEquals(PhotoStatus.Processing, photo.status)
            var ready: PortfolioItem? = null
            repeat(30) {
                if (ready == null) {
                    ready = api.portfolio().ok("portfolio").firstOrNull { it.id == photo.id && it.status == PhotoStatus.Ready }
                    if (ready == null) kotlinx.coroutines.delay(1_000)
                }
            }
            assertNotNull("processed within 30 s", ready)
            val variant = ready!!.url!!.substringAfterLast('/').substringBefore('-')
            assertTrue("the photo is on the page", page().contains(variant))
            assertTrue(api.deletePortfolioItem(photo.id) is ApiResult.Success)
            assertFalse("deleted — gone from the page", page().contains(variant))

            // Credits for the statistics and the settings: percent only.
            val usage = api.usage().ok("usage")
            assertTrue(usage.remainingPercent in 0..100)
            val today = LocalDate.now(ZoneId.of("Europe/Kyiv"))
            val stats = api.statsSummary(today.withDayOfMonth(1), today.plusDays(45), null).ok("stats")
            assertEquals("sources add up to all appointments", stats.appointments.total, stats.sources.sumOf { it.appointments })
            println("profile→landing: page ok; stats sources ${stats.sources.map { "${it.source.apiValue}/${it.referralSrc}=${it.appointments}" }}; usage ${usage.remainingPercent}%")

            api.updateTenantProfile(
                district.version,
                TenantProfileChanges(
                    city = Patch(original.city),
                    address = Patch(original.address),
                    addressPrecision = original.addressPrecision,
                    phonePublic = Patch(original.contacts.phonePublic),
                    instagramUsername = Patch(original.contacts.instagramUsername),
                    viberUrl = Patch(original.contacts.viberUrl),
                ),
            ).ok("profile back")
        } finally {
            api.updateLanding(originalDraft)
            api.publishLanding()
            api.logout()
        }
    }

    /** A real JPEG as the app sends after preparing a photo. */
    private fun jpeg(width: Int, height: Int): ByteArray {
        System.setProperty("java.awt.headless", "true")
        val image = java.awt.image.BufferedImage(width, height, java.awt.image.BufferedImage.TYPE_INT_RGB)
        for (x in 0 until width) for (y in 0 until height) image.setRGB(x, y, (x * 255 / width shl 16) or (y * 255 / height shl 8) or 160)
        return java.io.ByteArrayOutputStream().use { out ->
            check(javax.imageio.ImageIO.write(image, "jpg", out))
            out.toByteArray()
        }
    }

    /**
     * Plan 1.4.7: a booking made on the booking page reaches the open app by the realtime stream within 3 s (no staging
     * yet — a local stack with Horizon, which publishes the events), and the token of tenant A gets no events of tenant
     * B. B is optional: `NAILS_LIVE_PHONE_B`, `NAILS_LIVE_CODE_B` (`auth:login-code` on the stack) and
     * `NAILS_LIVE_SLUG_B` (the demo studio `demo-studio`); without them only A is checked.
     */
    @Test
    fun realtimeBringsAWebBookingWithinThreeSecondsAndOnlyToItsTenant() = runBlocking<Unit> {
        assumeTrue("NAILS_LIVE_API is not set", baseUrl != null)
        val config = NetworkConfig(baseUrl!!, appVersionCode = 1)
        val http = createOkHttpClient(config, tokens, extraInterceptors = emptyList())
        api = RetrofitMasterNetworkDataSource(createMasterApi(config, http), json)
        tokens.token = api.issueToken(phone, code, "live-check-${UUID.randomUUID()}", "LiveServerCheckTest").ok("sign-in").token
        val zone = api.me().ok("me").timeZone
        val realtime = OkHttpRealtimeClient(realtimeHttpClient(http, extraInterceptors = emptyList()))
        val streamA = LiveStream(realtime, api.realtimeToken().ok("realtime token"), this)
        streamA.awaitOpen()

        val service = api.services().ok("services").first { it.isActive && it.kind == ServiceKind.Main && it.isBookableOnline }
        val day = (21L..35L).map { LocalDate.now(zone).plusDays(it) }
            .first { it.dayOfWeek != DayOfWeek.SATURDAY && it.dayOfWeek != DayOfWeek.SUNDAY && publicSlots(service.id, it).isNotEmpty() }
        val sent = System.nanoTime()
        val (booked, answer) = publicBookingAttempt(service.id, day, "Реалтайм Перевірка", "+38067" + (1_000_000..9_999_999).random())
        assertEquals("public booking: $answer", 201, booked)
        val received = streamA.next("calendar.changed", REALTIME_LIMIT_MS)
        assertNotNull("calendar.changed within 3 s", received)
        val (arrived, event) = received!!
        val elapsedMs = (arrived - sent) / 1_000_000
        println("realtime: calendar.changed $elapsedMs ms after the booking was sent: ${event.data}")
        assertTrue("arrived in $elapsedMs ms", elapsedMs <= REALTIME_LIMIT_MS)
        val dates = json.parseToJsonElement(event.data).jsonObject
        assertEquals(day.toString(), dates["from"]?.jsonPrimitive?.contentOrNull)
        assertEquals(day.toString(), dates["to"]?.jsonPrimitive?.contentOrNull)

        val phoneB = System.getenv("NAILS_LIVE_PHONE_B")
        val codeB = System.getenv("NAILS_LIVE_CODE_B")
        val slugB = System.getenv("NAILS_LIVE_SLUG_B") ?: "demo-studio"
        if (phoneB != null && codeB != null) {
            val tokensB = object : AuthTokenProvider {
                @Volatile var token: String? = null

                override fun currentToken(): String? = token

                override fun onUnauthorized(token: String) = Unit
            }
            val httpB = createOkHttpClient(config, tokensB, extraInterceptors = emptyList())
            val apiB = RetrofitMasterNetworkDataSource(createMasterApi(config, httpB), json)
            tokensB.token = apiB.issueToken(phoneB, codeB, "live-check-${UUID.randomUUID()}", "LiveServerCheckTest B").ok("sign-in B").token
            val streamB = LiveStream(realtime, apiB.realtimeToken().ok("realtime token B"), this)
            streamB.awaitOpen()
            val serviceB = apiB.services().ok("services B").first { it.isActive && it.kind == ServiceKind.Main && it.isBookableOnline }
            val dayB = (21L..35L).map { LocalDate.now(zone).plusDays(it) }
                .first { it.dayOfWeek != DayOfWeek.SATURDAY && it.dayOfWeek != DayOfWeek.SUNDAY && publicSlots(serviceB.id, it, slugB).isNotEmpty() }

            // B's booking: B gets it, A does not.
            val (bookedB, answerB) = publicBookingAttempt(serviceB.id, dayB, "Реалтайм Студія", "+38067" + (1_000_000..9_999_999).random(), slugOverride = slugB)
            assertEquals("public booking B: $answerB", 201, bookedB)
            assertNotNull("tenant B gets its own event", streamB.next("calendar.changed", REALTIME_LIMIT_MS))
            assertNull("tenant A gets no event of tenant B", streamA.next("calendar.changed", REALTIME_LIMIT_MS))

            // And the other way round.
            val (bookedA, answerA) = publicBookingAttempt(service.id, day, "Реалтайм Друга", "+38067" + (1_000_000..9_999_999).random())
            assertEquals("public booking A: $answerA", 201, bookedA)
            assertNotNull("tenant A gets its own event", streamA.next("calendar.changed", REALTIME_LIMIT_MS))
            assertNull("tenant B gets no event of tenant A", streamB.next("calendar.changed", REALTIME_LIMIT_MS))
            streamB.close()
            apiB.logout()
        }
        streamA.close()
        api.logout()
    }

    /** One SSE connection of the real client; events with the moment they arrived. */
    private class LiveStream(client: RealtimeClient, token: RealtimeToken, scope: CoroutineScope) {
        private val opened = CompletableDeferred<Unit>()
        private val events = Channel<Pair<Long, RealtimeEvent.Message>>(Channel.UNLIMITED)
        private val job = scope.launch(Dispatchers.IO) {
            try {
                client.events(token).collect { event ->
                    when (event) {
                        RealtimeEvent.Opened -> opened.complete(Unit)
                        is RealtimeEvent.Message -> events.send(System.nanoTime() to event)
                    }
                }
            } catch (e: RealtimeStreamException) {
                opened.completeExceptionally(e)
            }
        }

        suspend fun awaitOpen() = withTimeout(OPEN_LIMIT_MS) { opened.await() }

        /** The next event of [type] within [timeoutMs], or null. */
        suspend fun next(type: String, timeoutMs: Long): Pair<Long, RealtimeEvent.Message>? = withTimeoutOrNull(timeoutMs) {
            var found: Pair<Long, RealtimeEvent.Message>? = null
            while (found == null) {
                val event = events.receive()
                if (event.second.type == type) found = event
            }
            found
        }

        fun close() = job.cancel()

        private companion object {
            const val OPEN_LIMIT_MS = 10_000L
        }
    }

    private fun publicSlots(serviceId: String, date: LocalDate, pageSlug: String = slug): List<String> {
        val (_, slots) = call(
            Request.Builder().url("${baseUrl}api/public/v1/$pageSlug/availability/slots?service=$serviceId&date=$date")
                .header("Accept", "application/json").build(),
        )
        return slots["data"]?.jsonObject?.get("slots")?.jsonArray?.map { it.jsonObject["start"]!!.jsonPrimitive.content }.orEmpty()
    }

    private fun publicSlotsStatus(serviceId: String, date: LocalDate): Int = call(
        Request.Builder().url("${baseUrl}api/public/v1/$slug/availability/slots?service=$serviceId&date=$date")
            .header("Accept", "application/json").build(),
    ).first

    private fun String.localTime(zone: ZoneId): LocalTime = OffsetDateTime.parse(this).atZoneSameInstant(zone).toLocalTime()

    /** A booking from the public page with [clientPhone]; the answer as it is (201, or 422 `contact_master`). */
    private fun publicBookingAttempt(
        serviceId: String,
        date: LocalDate,
        name: String,
        clientPhone: String,
        src: String? = null,
        slugOverride: String? = null,
    ): Pair<Int, JsonObject> {
        val pageSlug = slugOverride ?: slug
        val public = "${baseUrl}api/public/v1/$pageSlug"
        val (_, consent) = call(Request.Builder().url("$public/consent").header("Accept", "application/json").build())
        val version = consent["data"]!!.jsonObject["version"]!!.jsonPrimitive.content
        val body = buildJsonObject {
            put("service_id", serviceId)
            put("start", publicSlots(serviceId, date, pageSlug).first())
            put("name", name)
            put("phone", clientPhone)
            putJsonObject("consent") { put("document_version", version) }
            put("turnstile_token", "XXXX.DUMMY.TOKEN.XXXX")
            src?.let { put("src", it) }
        }
        return call(
            Request.Builder().url("$public/bookings").header("Accept", "application/json")
                .header("Idempotency-Key", UUID.randomUUID().toString())
                .post(body.toString().toRequestBody(JSON)).build(),
        )
    }

    /** A past visit; a weekend day is outside the hours, which the master confirms. */
    private suspend fun pastVisit(serviceId: String, date: LocalDate, zone: ZoneId, name: String, hour: Int = 10): Appointment {
        val start = date.atTime(hour, 0).atZone(zone).toOffsetDateTime()
        val request = NewAppointment(ClientChoice.New(name, null), serviceId, emptyList(), null, start, false, false, null)
        val first = api.createAppointment(request, UUID.randomUUID().toString())
        if (first is ApiResult.Success) return first.value
        val error = first.failure("past visit")
        assertEquals(ProblemCode.OUTSIDE_HOURS_CONFIRMATION_REQUIRED, error.problemCode)
        return api.createAppointment(request.copy(outsideHours = true), UUID.randomUUID().toString()).ok("past visit outside hours")
    }

    private fun callRaw(request: Request): Pair<Int, String> = plain.newCall(request).execute().use { it.code to it.body.string() }

    private fun call(request: Request): Pair<Int, JsonObject> = plain.newCall(request).execute().use { response ->
        val body = response.body.string()
        response.code to (if (body.isBlank()) JsonObject(emptyMap()) else json.parseToJsonElement(body).jsonObject)
    }

    private fun Request.Builder.authorized() = header("Authorization", "Bearer ${tokens.token}").header("Accept", "application/json")

    /** The tenant's default rules with `confirmation_mode = manual` for [block], restored after it. */
    private suspend fun withManualConfirmation(block: suspend () -> Unit) {
        val rulesUrl = "${baseUrl}api/v1/booking-rules"
        val (_, current) = call(Request.Builder().url(rulesUrl).authorized().build())
        val rules = current["data"]!!.jsonObject
        fun putMode(mode: String) {
            val body = JsonObject(rules.filterKeys { it != "version" } + ("confirmation_mode" to JsonPrimitive(mode)))
            val (status, answer) = call(Request.Builder().url(rulesUrl).authorized().put(body.toString().toRequestBody(JSON)).build())
            assertEquals("PUT booking-rules: $answer", 200, status)
        }
        putMode("manual")
        try {
            block()
        } finally {
            putMode(rules["confirmation_mode"]!!.jsonPrimitive.content)
        }
    }

    /** A booking from the public page (Turnstile test keys in dev); returns the appointment id seen by the master. */
    private suspend fun publicBooking(serviceId: String, date: LocalDate, zone: ZoneId, name: String): String {
        val public = "${baseUrl}api/public/v1/$slug"
        val (_, consent) = call(Request.Builder().url("$public/consent").header("Accept", "application/json").build())
        val version = consent["data"]!!.jsonObject["version"]!!.jsonPrimitive.content
        val (_, slots) = call(Request.Builder().url("$public/availability/slots?service=$serviceId&date=$date").header("Accept", "application/json").build())
        val start = slots["data"]!!.jsonObject["slots"]!!.jsonArray.first().jsonObject["start"]!!.jsonPrimitive.content
        val body = buildJsonObject {
            put("service_id", serviceId)
            put("start", start)
            put("name", name)
            put("phone", "+38067" + (1_000_000..9_999_999).random())
            putJsonObject("consent") { put("document_version", version) }
            put("turnstile_token", "XXXX.DUMMY.TOKEN.XXXX")
        }
        val (status, answer) = call(
            Request.Builder().url("$public/bookings").header("Accept", "application/json")
                .header("Idempotency-Key", UUID.randomUUID().toString())
                .post(body.toString().toRequestBody(JSON)).build(),
        )
        assertEquals("public booking: $answer", 201, status)
        assertEquals("pending", answer["data"]!!.jsonObject["status"]!!.jsonPrimitive.content)
        val startsAt = OffsetDateTime.parse(answer["data"]!!.jsonObject["starts_at"]!!.jsonPrimitive.content)
        val day = startsAt.atZoneSameInstant(zone).toLocalDate()
        val found = api.appointments(day, day, setOf(AppointmentStatus.Pending)).ok("pending of the day").firstOrNull { it.clientName == name }
        assertNotNull("the master sees the web booking $name", found)
        return found!!.id
    }

    private companion object {
        val JSON = "application/json".toMediaType()

        /** Plan 1.4.7: "≤ 3 с на staging". */
        const val REALTIME_LIMIT_MS = 3_000L
    }
}
