package ua.nails.core.network

import java.time.DayOfWeek
import java.time.LocalDate
import java.time.LocalTime
import java.time.OffsetDateTime
import java.time.ZoneId
import java.util.UUID
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.buildJsonObject
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.put
import kotlinx.serialization.json.putJsonObject
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Test
import ua.nails.core.model.Appointment
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.CancelReason
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.NewAppointment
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
    }
}
