package ua.nails.core.network

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlinx.coroutines.test.runTest
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Headers.Companion.headersOf
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentSource
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.ClientChanges
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.NewAppointment
import ua.nails.core.model.NewClient
import ua.nails.core.model.Reschedule
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Money
import ua.nails.core.model.TenantMode

/**
 * Replays responses of the server through the whole network stack. Fixtures live in `src/test/resources/server-v0`;
 * where each one comes from (recorded from the dev server or built from the server's own tests) is listed in the
 * README.md next to them. Re-record them when the server contract changes (architecture 7.12–7.15,
 * `openapi/openapi.json` of the server; `docs/api-contract-v0.md`).
 */
class ServerContractV0Test {
    private lateinit var server: MockWebServer
    private val tokens = Tokens()
    private val status = DefaultServerStatus()
    private lateinit var source: MasterNetworkDataSource

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
        val config = NetworkConfig(baseUrl = server.url("/").toString(), appVersionCode = 1)
        source = RetrofitMasterNetworkDataSource(
            createMasterApi(config, createOkHttpClient(config, tokens, extraInterceptors = emptyList(), serverStatus = status)),
            NetworkJson,
        )
    }

    @After
    fun tearDown() = server.close()

    private fun fixture(name: String): String =
        requireNotNull(javaClass.getResource("/server-v0/$name")) { "No fixture $name" }.readText()

    private fun reply(code: Int, name: String, contentType: String = "application/json", vararg headers: String) =
        server.enqueue(
            MockResponse(code = code, headers = headersOf("Content-Type", contentType, *headers), body = fixture(name)),
        )

    @Test
    fun calendarDaysWithDayOffIntervalsAndAppointmentAreRead() = runTest {
        tokens.token = "t"
        reply(200, "calendar_200.json")

        val calendar = (source.calendar(LocalDate.of(2026, 12, 6), LocalDate.of(2026, 12, 7)) as ApiResult.Success).value

        val request = server.takeRequest()
        assertEquals("/api/v1/calendar", request.url.encodedPath)
        assertEquals("2026-12-06", request.url.queryParameter("from"))
        assertEquals("2026-12-07", request.url.queryParameter("to"))
        assertEquals(ZoneId.of("Europe/Kyiv"), calendar.timeZone)
        assertEquals(0L, calendar.calendarVersion)
        val (sunday, monday) = calendar.days
        assertEquals(LocalDate.of(2026, 12, 6), sunday.date)
        assertEquals("a day off still lists the master", 1, sunday.staff.size)
        assertEquals(emptyList<Any>(), sunday.staff.single().workIntervals)
        val master = monday.staff.single()
        assertEquals(
            listOf("09:00" to "13:00", "14:00" to "18:00"),
            master.workIntervals.map { it.start.toLocalTime().toString() to it.end.toLocalTime().toString() },
        )
        assertEquals(OffsetDateTime.parse("2026-12-07T13:00:00+02:00"), master.breaks.single().start)
        val appointment = monday.appointments.single()
        assertEquals(master.staffId, appointment.staffId)
        assertEquals(AppointmentStatus.Confirmed, appointment.status)
        assertEquals(OffsetDateTime.parse("2026-12-07T10:00:00+02:00"), appointment.startsAt)
        assertEquals(15, appointment.bufferAfterMin)
        assertEquals("Ірина", appointment.clientName)
        assertEquals(listOf("Манікюр"), appointment.serviceNames)
    }

    @Test
    fun calendarPeriodErrorNamesTheField() = runTest {
        tokens.token = "t"
        reply(422, "calendar_422_validation_failed.json", "application/problem+json")

        val error = (source.calendar(LocalDate.of(2026, 12, 1), LocalDate.of(2026, 12, 7)) as ApiResult.Failure).error

        assertEquals(ProblemCode.VALIDATION_FAILED, error.problemCode)
        assertEquals(setOf("to"), (error as ApiError.Http).problem?.fieldErrors?.keys)
    }

    @Test
    fun platformProblemsOfTask127KeepTheirCodes() = runTest {
        tokens.token = "t"
        reply(412, "problem_412_version_mismatch.json", "application/problem+json")
        reply(428, "problem_428_precondition_required.json", "application/problem+json")
        reply(429, "problem_429_too_many_requests.json", "application/problem+json", "Retry-After", "17")

        val stale = (source.me() as ApiResult.Failure).error
        val noVersion = (source.me() as ApiResult.Failure).error
        val throttled = (source.me() as ApiResult.Failure).error

        assertEquals(412, (stale as ApiError.Http).status)
        assertEquals(ProblemCode.VERSION_MISMATCH, stale.problemCode)
        assertEquals(ProblemCode.PRECONDITION_REQUIRED, noVersion.problemCode)
        assertEquals(17L, (throttled as ApiError.RateLimited).retryAfterSeconds)
        assertEquals(ProblemCode.TOO_MANY_REQUESTS, throttled.problemCode)
    }

    @Test
    fun updateRequiredCarriesTheMinimumVersion() = runTest {
        reply(426, "problem_426_app_update_required.json", "application/problem+json")

        val error = (source.me() as ApiResult.Failure).error

        assertEquals(5, (error as ApiError.UpdateRequired).problem?.intExtension("min_app_version"))
        assertEquals(UpdateRequired(minAppVersion = 5), status.updateRequired.value)
    }

    @Test
    fun issuedTokenIsRead() = runTest {
        reply(201, "auth_token_201.json")

        val token = (source.issueToken("+380501111111", "123456", "device", "Pixel") as ApiResult.Success).value

        assertEquals("01a24a0a-0000-7000-8000-000000000000|" + "f".repeat(40), token.token)
        assertEquals(OffsetDateTime.parse("2027-03-06T08:32:18+02:00"), token.expiresAt)
    }

    @Test
    fun profileOfASoloOwnerWithoutNameIsRead() = runTest {
        tokens.token = "t"
        reply(200, "me_200.json")

        val me = (source.me() as ApiResult.Success).value

        assertNull(me.userName)
        assertEquals("01a24a0a-0034-7e8b-ac27-240f7c1cc021", me.tenantId)
        assertEquals("Майстер Альфа", me.tenantName)
        assertEquals(TenantMode.Solo, me.tenantMode)
        assertEquals(MembershipRole.Owner, me.role)
        assertEquals(ZoneId.of("Europe/Kyiv"), me.timeZone)
        assertEquals(listOf("Майстер Альфа"), me.staff.map { it.displayName })
    }

    @Test
    fun appointmentsOfTwoCursorPagesAreRead() = runTest {
        tokens.token = "t"
        reply(200, "appointments_page1_200.json")
        reply(200, "appointments_page2_200.json")

        val list = (source.appointments(LocalDate.of(2026, 12, 7), LocalDate.of(2026, 12, 7)) as ApiResult.Success).value

        server.takeRequest()
        val second = server.takeRequest()
        assertEquals("the app follows meta.next_cursor", true, second.url.queryParameter("cursor")?.isNotBlank())
        assertEquals(listOf("Тест Плейрайт", "Ірина Апі"), list.map { it.clientName })
        val booked = list[1]
        assertEquals(AppointmentStatus.Confirmed, booked.status)
        assertEquals(OffsetDateTime.parse("2026-12-07T10:45:00+02:00"), booked.startsAt)
        assertEquals(OffsetDateTime.parse("2026-12-07T12:15:00+02:00"), booked.endsAt)
        assertEquals("+380671234500", booked.clientPhone)
        assertEquals(listOf("Манікюр із покриттям гель-лаком"), booked.services)
        assertEquals(Money(65_000, "UAH"), booked.totalPrice)
        assertNull(booked.clientComment)
    }

    @Test
    fun wrongCodeIsAValidationProblemOfTheCodeField() = runTest {
        reply(422, "auth_token_422_login_code_invalid.json", "application/problem+json")

        val error = (source.issueToken("+380501111111", "000000", "device", "Pixel") as ApiResult.Failure).error

        error as ApiError.Http
        assertEquals(422, error.status)
        assertEquals("login_code_invalid", error.problem?.code)
        assertEquals(setOf("code"), error.problem?.fieldErrors?.keys)
    }

    @Test
    fun codeWithoutActiveMembershipKeepsItsProblemCode() = runTest {
        reply(403, "auth_token_403_no_active_membership.json", "application/problem+json")

        val error = (source.issueToken("+380503333333", "123456", "device", "Pixel") as ApiResult.Failure).error

        error as ApiError.Http
        assertEquals(403, error.status)
        assertEquals(ProblemCode.NO_ACTIVE_MEMBERSHIP, error.problem?.code)
    }

    @Test
    fun appointmentDetailsOfTask125AreRead() = runTest {
        tokens.token = "t"
        reply(200, "appointment_200.json")

        val appointment = (source.appointment("01a24bff-8bd5-73ba-81cf-ed77ebcf34b1") as ApiResult.Success).value

        assertEquals("/api/v1/appointments/01a24bff-8bd5-73ba-81cf-ed77ebcf34b1", server.takeRequest().url.encodedPath)
        assertEquals(AppointmentStatus.Confirmed, appointment.status)
        assertEquals(AppointmentSource.StaffApp, appointment.source)
        assertEquals("01a24bee-669f-7a24-b730-b5fdeb45dd9c", appointment.staffId)
        assertEquals("01a24bff-8bcb-7000-bba3-f36a83a0d553", appointment.clientId)
        assertEquals("Тест Контракт", appointment.clientName)
        assertEquals("+380671112233", appointment.clientPhone)
        val item = appointment.items.single()
        assertEquals("01a24bee-66ae-72d0-a6d7-227417f06353", item.serviceId)
        assertEquals(ServiceKind.Main, item.kind)
        assertEquals(60, item.durationMin)
        assertEquals(Money(40_000, "UAH"), item.price)
        assertEquals(60, appointment.totalDurationMin)
        assertNull(appointment.finalPrice)
        assertEquals("Нотатка контракту", appointment.staffNote)
        assertEquals(false, appointment.outsideHours)
        assertEquals(OffsetDateTime.parse("2026-12-06T17:36:08+02:00"), appointment.confirmedAt)
        assertNull(appointment.cancelledAt)
        assertEquals(1L, appointment.version)
    }

    @Test
    fun bookingByTheMasterAnswersWithTheAppointment() = runTest {
        tokens.token = "t"
        reply(201, "appointment_create_201.json")

        val created = (
            source.createAppointment(
                NewAppointment(
                    client = ClientChoice.New("Тест Контракт", "+380671112233"),
                    serviceId = "01a24bee-66ae-72d0-a6d7-227417f06353",
                    addonIds = emptyList(),
                    staffId = null,
                    start = OffsetDateTime.parse("2026-12-10T10:15:00+02:00"),
                    outsideHours = false,
                    notifyClient = true,
                    staffNote = "Нотатка контракту",
                ),
                "6f1c1d2e-0000-4000-8000-000000000001",
            ) as ApiResult.Success
            ).value

        assertEquals("6f1c1d2e-0000-4000-8000-000000000001", server.takeRequest().headers[HEADER_IDEMPOTENCY_KEY])
        assertEquals("01a24bff-8bd5-73ba-81cf-ed77ebcf34b1", created.id)
        assertEquals(OffsetDateTime.parse("2026-12-10T10:15:00+02:00"), created.startsAt)
    }

    @Test
    fun takenSlotCarriesThreeAlternatives() = runTest {
        tokens.token = "t"
        reply(409, "problem_409_slot_taken.json", "application/problem+json")

        val error = (source.reschedule("a1", reschedule(), version = 1) as ApiResult.Failure).error

        assertEquals(ProblemCode.SLOT_TAKEN, error.problemCode)
        assertEquals(
            listOf("09:00", "09:15", "11:15"),
            error.slotAlternatives.map { it.start.toLocalTime().toString() },
        )
        assertEquals(OffsetDateTime.parse("2026-12-10T10:00:00+02:00"), error.slotAlternatives.first().end)
        assertEquals("01a24bee-669f-7a24-b730-b5fdeb45dd9c", error.slotAlternatives.first().staffId)
    }

    @Test
    fun outsideHoursAndInvalidTransitionKeepTheirCodes() = runTest {
        tokens.token = "t"
        reply(422, "problem_422_outside_hours.json", "application/problem+json")
        reply(422, "problem_422_invalid_status_transition.json", "application/problem+json")

        val outside = (source.reschedule("a1", reschedule(), version = null) as ApiResult.Failure).error
        val transition = (source.appointmentAction("a1", AppointmentAction.NoShow, version = null) as ApiResult.Failure).error

        assertEquals(ProblemCode.OUTSIDE_HOURS_CONFIRMATION_REQUIRED, outside.problemCode)
        assertEquals(ProblemCode.INVALID_STATUS_TRANSITION, transition.problemCode)
        assertEquals("confirmed", transition.problem?.stringExtension("appointment_status"))
        assertEquals(emptyList<Any>(), transition.slotAlternatives)
    }

    @Test
    fun servicesAvailabilityAndClientSearchAreRead() = runTest {
        tokens.token = "t"
        reply(200, "services_200.json")
        reply(200, "availability_200.json")
        reply(200, "clients_search_200.json")
        val date = LocalDate.of(2026, 12, 10)

        val services = (source.services() as ApiResult.Success).value
        val availability = (source.staffAvailability("01a24bee-66ae-72d0-a6d7-227417f06353", emptyList(), null, date, date) as ApiResult.Success).value
        val clients = (source.searchClients("контракт", 10) as ApiResult.Success).value

        assertEquals(listOf(1, 2, 3, 4), services.map { it.position })
        assertEquals("Манікюр гігієнічний", services[1].name)
        assertEquals(Money(40_000, "UAH"), services[1].price)
        assertEquals(60, services[1].durationMin)
        assertEquals(ServiceKind.Main, services[1].kind)
        server.takeRequest()
        val slotsRequest = server.takeRequest()
        assertEquals("/api/v1/availability", slotsRequest.url.encodedPath)
        assertEquals("2026-12-10", slotsRequest.url.queryParameter("from"))
        assertNull("the master themselves", slotsRequest.url.queryParameter("staff"))
        assertEquals(ZoneId.of("Europe/Kyiv"), availability.timeZone)
        assertEquals(Money(40_000, "UAH"), availability.offers.single().price)
        val slots = availability.days.single { it.date == date }.slots
        assertEquals("09:00", slots.first().start.toLocalTime().toString())
        assertEquals(OffsetDateTime.parse("2026-12-10T10:00:00+02:00"), slots.first().end)
        assertTrue("windows clients see too are starred", slots.any { it.recommended })
        assertEquals(listOf("01a24bee-669f-7a24-b730-b5fdeb45dd9c"), slots.first().staffIds)
        assertEquals("контракт", server.takeRequest().url.queryParameter("q"))
        assertEquals(listOf("Тест Контракт"), clients.map { it.displayName })
        assertEquals("+380671112233", clients.single().phone)
        assertEquals(1, clients.single().visitsCount)
    }

    @Test
    fun clientListPagesAndTheLenaSearchAreRead() = runTest {
        tokens.token = "t"
        reply(200, "clients_page_200.json")
        reply(200, "clients_search_lena_200.json")

        val page = (source.clients(null, blockedOnly = false, cursor = null, pageSize = 2) as ApiResult.Success).value
        val found = (source.clients("Лєна", blockedOnly = false, cursor = null, pageSize = 50) as ApiResult.Success).value

        assertEquals(listOf("Ірина Демо", "Лена Контракт"), page.items.map { it.displayName })
        assertTrue("more clients follow", !page.nextCursor.isNullOrBlank())
        val first = page.items.first()
        assertEquals("+380670000002", first.phone)
        assertEquals("staff_app", first.firstChannel)
        assertEquals(3, first.visitsCount)
        assertEquals(1L, first.version)
        assertEquals(OffsetDateTime.parse("2026-12-06T18:23:21+02:00"), first.createdAt)
        val listRequest = server.takeRequest()
        assertEquals("/api/v1/clients", listRequest.url.encodedPath)
        assertEquals("2", listRequest.url.queryParameter("per_page"))
        assertNull(listRequest.url.queryParameter("q"))
        // Plan 1.4.3: "Лєна" finds Олена (the everyday forms are the server's, architecture 7.20).
        assertEquals("Лєна", server.takeRequest().url.queryParameter("q"))
        assertTrue(found.items.any { it.displayName == "Олена Демо" })
        assertNull("a search has one page", found.nextCursor)
    }

    @Test
    fun clientCardHistoryAndChangesAreRead() = runTest {
        tokens.token = "t"
        reply(200, "client_200.json")
        reply(200, "client_history_200.json")
        reply(201, "client_create_201.json")
        reply(200, "client_update_200.json")
        reply(200, "client_block_200.json")

        val card = (source.client("01a24c2a-c3ee-7e83-8ee0-34200459d43b") as ApiResult.Success).value
        val history = (source.clientHistory(card.id, cursor = null, pageSize = 2) as ApiResult.Success).value
        val created = (source.createClient(NewClient("Лена Контракт", "0671119900", "Записалась телефоном")) as ApiResult.Success).value
        val updated = (source.updateClient("01a24c2b-37b5-7d47-870e-b0edb4f5b14f", 1, ClientChanges(notes = "Любить нюд")) as ApiResult.Success).value
        val blocked = (source.blockClient(created.id, "Двічі не прийшла") as ApiResult.Success).value

        assertEquals("Олена Демо", card.displayName)
        assertEquals(3, card.visitsCount)
        assertEquals(false, card.isBlocked)
        assertEquals(2, history.items.size)
        assertTrue("newest first", history.items[0].startsAt.isAfter(history.items[1].startsAt))
        assertEquals("Олена Демо", history.items.first().clientName)
        assertTrue(!history.nextCursor.isNullOrBlank())
        assertEquals("+380671119900", created.phone)
        assertEquals("Записалась телефоном", created.notes)
        assertEquals("Любить нюд", updated.notes)
        assertEquals(2L, updated.version)
        assertTrue(blocked.isBlocked)
        assertEquals("Двічі не прийшла", blocked.blockedReason)
        assertEquals("01a24c2a-c3ae-7b91-bf06-b4ba2202aa9f", blocked.blockedBy)
        assertEquals(OffsetDateTime.parse("2026-12-06T18:23:51+02:00"), blocked.blockedAt)
        server.takeRequest()
        assertEquals("/api/v1/clients/01a24c2a-c3ee-7e83-8ee0-34200459d43b/history", server.takeRequest().url.encodedPath)
        server.takeRequest()
        val patch = server.takeRequest()
        assertEquals("PATCH", patch.method)
        assertEquals("1", patch.headers["If-Match"])
    }

    @Test
    fun mergeRevertAndTheirRefusalsAreRead() = runTest {
        tokens.token = "t"
        reply(201, "client_merge_201.json")
        reply(200, "client_merge_revert_200.json")
        reply(422, "problem_422_merge_already_reverted.json", "application/problem+json")
        reply(422, "problem_422_client_phone_taken.json", "application/problem+json")

        val merge = (source.mergeClients("01a24c2b-379f-7c10-9999-5e0383af4a13", "01a24c2b-37b5-7d47-870e-b0edb4f5b14f") as ApiResult.Success).value
        val reverted = (source.revertClientMerge(merge.id) as ApiResult.Success).value
        val again = (source.revertClientMerge(merge.id) as ApiResult.Failure).error
        val taken = (source.createClient(NewClient("Хтось Інший", "+380670000001", null)) as ApiResult.Failure).error

        assertEquals("01a24c2b-382e-7160-8807-334d141c15b1", merge.id)
        assertNull(merge.revertedAt)
        assertEquals("Лена Контракт", merge.fromClient.displayName)
        assertEquals("the phone moved into the client that stayed", "+380671119900", merge.intoClient.phone)
        assertTrue("the blacklist moved too", merge.intoClient.isBlocked)
        assertEquals(merge.id, reverted.id)
        assertTrue(reverted.revertedAt != null)
        assertNull("the phone went back", reverted.intoClient.phone)
        assertEquals(ProblemCode.VALIDATION_FAILED, again.problemCode)
        assertEquals(listOf("Це об'єднання вже скасовано."), again.problem?.fieldErrors?.get("merge"))
        assertEquals(
            listOf("Цей номер уже має інший клієнт. Знайдіть його в пошуку або об'єднайте клієнтів."),
            taken.problem?.fieldErrors?.get("phone"),
        )
    }

    private fun reschedule() = Reschedule(
        start = OffsetDateTime.parse("2026-12-10T10:30:00+02:00"),
        staffId = null,
        serviceId = null,
        addonIds = emptyList(),
        outsideHours = false,
        notifyClient = true,
    )

    private class Tokens : AuthTokenProvider {
        @Volatile var token: String? = null

        override fun currentToken(): String? = token

        override fun onUnauthorized(token: String) = Unit
    }
}
