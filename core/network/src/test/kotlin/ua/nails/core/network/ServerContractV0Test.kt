package ua.nails.core.network

import java.time.DayOfWeek
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Headers.Companion.headersOf
import okhttp3.HttpUrl.Companion.toHttpUrl
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import ua.nails.core.model.AccentPreset
import ua.nails.core.model.AddressPrecision
import ua.nails.core.model.CreditState
import ua.nails.core.model.CreditUsage
import ua.nails.core.model.LandingBlock
import ua.nails.core.model.LandingContactKind
import ua.nails.core.model.LandingPhotoSlot
import ua.nails.core.model.PhotoStatus
import ua.nails.core.model.PhotoUpload
import ua.nails.core.model.TenantContacts
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentSource
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.ClientChanges
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.ConfirmationMode
import ua.nails.core.model.DayMinute
import ua.nails.core.model.ExceptionMode
import ua.nails.core.model.IntervalKind
import ua.nails.core.model.NewService
import ua.nails.core.model.Patch
import ua.nails.core.model.RuleOverrides
import ua.nails.core.model.ScheduleExceptionDraft
import ua.nails.core.model.ScheduleInterval
import ua.nails.core.model.ServiceChanges
import ua.nails.core.model.StaffChanges
import ua.nails.core.model.StaffServiceSetting
import ua.nails.core.model.NewAppointment
import ua.nails.core.model.NewClient
import ua.nails.core.model.Reschedule
import ua.nails.core.model.ServiceKind
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.Money
import ua.nails.core.model.TenantMode
import ua.nails.core.model.InstagramShare
import ua.nails.core.model.TelegramShare
import ua.nails.core.model.ViberShare
import ua.nails.core.model.NotOfferedReason
import ua.nails.core.model.OnlineBooking
import ua.nails.core.model.SlotService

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
    fun theDemoDayOfNineAppointmentsKeepsItsCalendarVersionOnEveryDay() = runTest {
        tokens.token = "t"
        reply(200, "calendar_grid_200.json")

        val calendar = (source.calendar(LocalDate.of(2026, 12, 8), LocalDate.of(2026, 12, 10)) as ApiResult.Success).value

        assertEquals(23L, calendar.calendarVersion)
        assertEquals("each day knows the version it came with (the grid compares it with the slots)", listOf(23L, 23L, 23L), calendar.days.map { it.calendarVersion })
        val busy = calendar.days.last().staff.single()
        assertEquals(9, busy.appointments.size)
        assertEquals(listOf("13:00" to "14:00"), busy.breaks.map { it.start.toLocalTime().toString() to it.end.toLocalTime().toString() })
    }

    @Test
    fun calendarSlotsReadEveryMastersSlotsWithStepServiceAndState() = runTest {
        tokens.token = "t"
        reply(200, "calendar_slots_200.json")

        val slots = (source.calendarSlots(LocalDate.of(2026, 12, 8), LocalDate.of(2026, 12, 10)) as ApiResult.Success).value

        val request = server.takeRequest()
        assertEquals("/api/v1/calendar/slots", request.url.encodedPath)
        assertEquals("2026-12-08", request.url.queryParameter("from"))
        assertEquals("2026-12-10", request.url.queryParameter("to"))
        assertNull("no service: each master's own", request.url.queryParameter("service"))
        assertEquals(ZoneId.of("Europe/Kyiv"), slots.timeZone)
        assertEquals(23L, slots.calendarVersion)
        assertEquals(OffsetDateTime.parse("2026-12-07T01:14:00+02:00"), slots.asOf)
        assertNull(slots.serviceId)
        val master = slots.staff.single()
        assertEquals(OnlineBooking.Enabled, master.onlineBooking)
        assertEquals(SlotService("01a24d9d-4178-7dc6-adce-27824fb7903c", "Експрес-манікюр", 45), master.service)
        val quiet = master.days.first()
        assertEquals(LocalDate.of(2026, 12, 8), quiet.date)
        assertEquals(45, quiet.stepMin)
        assertEquals(
            listOf(
                "09:00" to NotOfferedReason.Compaction,
                "09:15" to null,
                "11:45" to null,
                "13:30" to null,
                "14:15" to NotOfferedReason.Compaction,
                "17:00" to NotOfferedReason.Compaction,
            ),
            quiet.slots.map { it.start.toLocalTime().toString() to it.notOfferedReason },
        )
        assertEquals("slots may overlap", OffsetDateTime.parse("2026-12-08T09:45:00+02:00"), quiet.slots.first().end)
        assertEquals(listOf(false, true, true, true, false, false), quiet.slots.map { it.offered })
        assertEquals(listOf("11:30"), slots.day(master.staffId, LocalDate.of(2026, 12, 10))?.slots?.map { it.start.toLocalTime().toString() })
    }

    @Test
    fun calendarSlotsReasonsOfStricterRulesAndOnlineBookingOff() = runTest {
        tokens.token = "t"
        reply(200, "calendar_slots_reasons_200.json")
        reply(200, "calendar_slots_booking_off_200.json")

        val strict = (source.calendarSlots(LocalDate.of(2026, 12, 7), LocalDate.of(2026, 12, 10)) as ApiResult.Success).value
        val reasons = strict.staff.single().days.flatMap { day -> day.slots.mapNotNull { it.notOfferedReason } }.toSet()
        assertEquals(
            setOf(NotOfferedReason.Past, NotOfferedReason.MinLead, NotOfferedReason.Compaction, NotOfferedReason.BeyondHorizon),
            reasons,
        )
        assertEquals(NotOfferedReason.BeyondHorizon, strict.staff.single().days.last().slots.single().notOfferedReason)

        val off = (source.calendarSlots(LocalDate.of(2026, 12, 8), LocalDate.of(2026, 12, 8)) as ApiResult.Success).value
        val master = off.staff.single()
        assertEquals(OnlineBooking.StaffDisabled, master.onlineBooking)
        assertTrue(master.days.single().slots.all { !it.offered && it.notOfferedReason == NotOfferedReason.OnlineBookingOff })
    }

    @Test
    fun calendarSlotsForAChosenServiceAndForTheStudio() = runTest {
        tokens.token = "t"
        reply(200, "calendar_slots_service_200.json")
        reply(200, "calendar_slots_studio_200.json")

        val gel = (source.calendarSlots(LocalDate.of(2026, 12, 10), LocalDate.of(2026, 12, 10), serviceId = "01a24d9d-4174-7902-8641-cbe68892b2b9") as ApiResult.Success).value
        assertEquals("01a24d9d-4174-7902-8641-cbe68892b2b9", server.takeRequest().url.queryParameter("service"))
        assertEquals("01a24d9d-4174-7902-8641-cbe68892b2b9", gel.serviceId)
        val day = gel.staff.single().days.single()
        assertEquals("90 minutes and a 15 minute buffer back to back", 105, day.stepMin)
        assertEquals("nothing fits between the nine appointments", emptyList<Any>(), day.slots)

        val studio = (source.calendarSlots(LocalDate.of(2026, 12, 8), LocalDate.of(2026, 12, 8)) as ApiResult.Success).value
        assertEquals(2, studio.staff.size)
        assertTrue(studio.staff.all { it.onlineBooking == OnlineBooking.Enabled && it.service?.durationMin == 90 })
        assertEquals(listOf(6, 6), studio.staff.map { it.days.single().slots.size })
    }

    @Test
    fun calendarSlotsAnswerAtMostSevenDaysAndAddonsNeedAService() = runTest {
        tokens.token = "t"
        reply(422, "problem_422_slots_period.json", "application/problem+json")

        val error = (source.calendarSlots(LocalDate.of(2026, 12, 8), LocalDate.of(2026, 12, 14)) as ApiResult.Failure).error
        assertEquals(ProblemCode.VALIDATION_FAILED, error.problemCode)
        assertEquals(setOf("to"), (error as ApiError.Http).problem?.fieldErrors?.keys)
        assertEquals(
            "eight days are not even sent",
            true,
            runCatching { source.calendarSlots(LocalDate.of(2026, 12, 8), LocalDate.of(2026, 12, 15)) }.isFailure,
        )
        assertEquals(true, runCatching { source.calendarSlots(LocalDate.of(2026, 12, 8), LocalDate.of(2026, 12, 8), addonIds = listOf("a")) }.isFailure)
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
        assertEquals(listOf("Марта Фікстура", "Софія Фікстура"), list.map { it.clientName })
        // Booked by the client through the QR link: web, label qr, confirmed at once (the fields of 1.2.7 and 1.2.12).
        val booked = list[0]
        assertEquals(AppointmentStatus.Confirmed, booked.status)
        assertEquals(AppointmentSource.Web, booked.source)
        assertEquals("qr", booked.referralSrc)
        assertEquals(OffsetDateTime.parse("2026-12-10T10:00:00+02:00"), booked.startsAt)
        assertEquals(OffsetDateTime.parse("2026-12-10T11:00:00+02:00"), booked.endsAt)
        assertEquals("+380671230010", booked.clientPhone)
        assertEquals(listOf("Манікюр гігієнічний"), booked.services)
        assertEquals(Money(40_000, "UAH"), booked.totalPrice)
        assertEquals(false, booked.outsideHours)
        assertEquals(OffsetDateTime.parse("2026-12-07T00:02:20+02:00"), booked.confirmedAt)
        assertNull(booked.cancelledAt)
        assertNull(booked.clientComment)
        // Booked by the master and cancelled at the client's request.
        val cancelled = list[1]
        assertEquals(AppointmentStatus.Cancelled, cancelled.status)
        assertEquals(AppointmentSource.StaffApp, cancelled.source)
        assertNull(cancelled.referralSrc)
        assertEquals(OffsetDateTime.parse("2026-12-07T00:02:20+02:00"), cancelled.cancelledAt)
        assertEquals("staff", cancelled.cancelledBy)
        assertEquals("client_cancelled", cancelled.cancelReason)
        assertEquals(2L, cancelled.version)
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

    // Services, schedule and booking rules (plan 1.4.4), recorded from a local server: see README.md of the fixtures.

    @Test
    fun catalogAndServiceChangesAreRead() = runTest {
        tokens.token = "t"
        reply(200, "catalog_services_200.json")
        reply(201, "service_create_201.json")
        reply(200, "service_update_200.json")
        reply(200, "service_aliases_200.json")
        reply(409, "problem_409_service_in_use.json", "application/problem+json")
        reply(422, "problem_422_combo_items.json", "application/problem+json")

        val catalog = (source.catalog() as ApiResult.Success).value
        val created = (
            source.createService(
                NewService(
                    kind = ServiceKind.Main,
                    name = "Манікюр для перевірки",
                    catalogServiceId = "01a24c51-68b4-717c-8649-dbe8531e4583",
                    catalogCategoryId = null,
                    description = null,
                    durationMin = 50,
                    priceMinor = 42_050,
                    priceIsFrom = true,
                    bufferAfterMin = 10,
                    isBookableOnline = true,
                    isActive = true,
                    addonIds = listOf("01a24c52-36b5-78d9-9bf1-d5afcb05f836"),
                    aliases = listOf("манік"),
                ),
            ) as ApiResult.Success
            ).value
        val updated = (
            source.updateService(
                created.id,
                created.version,
                ServiceChanges(name = "Манікюр перевірочний", description = Patch(null), bufferAfterMin = Patch(null), isBookableOnline = false),
            ) as ApiResult.Success
            ).value
        val named = (source.setServiceAliases(created.id, listOf("Манік", "гелька")) as ApiResult.Success).value
        val inUse = (source.deleteService("01a24c52-36b5-78d9-9bf1-d5afcb05f836") as ApiResult.Failure).error
        val tooFew = (source.setComboItems("01a24c52-3837-7c3d-a260-f656fbaafb66", listOf(created.id)) as ApiResult.Failure).error

        assertEquals("10 categories of the catalog", 10, catalog.size)
        val manicure = catalog.first()
        assertEquals("manicure", manicure.code)
        assertEquals("Манікюр класичний (обрізний)", manicure.items.first().name)
        assertEquals(ServiceKind.Main, manicure.items.first().defaultKind)
        assertTrue("манік" in manicure.items.first().synonyms)
        assertTrue("add-ons are in the catalog", catalog.flatMap { it.items }.any { it.defaultKind == ServiceKind.Addon })
        assertEquals("the category comes from the catalog item", manicure.id, created.catalogCategoryId)
        assertEquals(10, created.bufferAfterMin)
        assertEquals(Money(42_050, "UAH"), created.price)
        assertTrue(created.priceIsFrom)
        assertEquals(listOf("01a24c52-36b5-78d9-9bf1-d5afcb05f836"), created.addonIds)
        assertEquals(listOf("манік"), created.aliases)
        assertEquals("Манікюр перевірочний", updated.name)
        assertNull("back to the booking rules", updated.bufferAfterMin)
        assertEquals(false, updated.isBookableOnline)
        assertEquals(2L, updated.version)
        assertEquals("normalized by the server", listOf("гелька", "манік"), named.aliases)
        assertEquals(ProblemCode.SERVICE_IN_USE, inUse.problemCode)
        assertEquals(listOf("Манікюр і парафін"), inUse.serviceInUseCombos)
        assertEquals(ProblemCode.VALIDATION_FAILED, tooFew.problemCode)
        assertTrue(tooFew.problem?.fieldErrors?.containsKey("combo_item_ids") == true)

        assertEquals("/api/v1/catalog/services", server.takeRequest().url.encodedPath)
        val post = server.takeRequest()
        val body = NetworkJson.parseToJsonElement(post.body!!.utf8()).jsonObject
        assertEquals("main", body["kind"]?.jsonPrimitive?.content)
        assertNull("the server takes the category of a catalog item", body["catalog_category_id"])
        val patch = server.takeRequest()
        assertEquals("PATCH", patch.method)
        assertEquals("1", patch.headers["If-Match"])
        val patchBody = NetworkJson.parseToJsonElement(patch.body!!.utf8()).jsonObject
        assertEquals(JsonNull, patchBody["buffer_after_min"])
        assertEquals(setOf("name", "description", "buffer_after_min", "is_bookable_online"), patchBody.keys)
        assertEquals("PUT", server.takeRequest().method)
        assertEquals("DELETE", server.takeRequest().method)
    }

    @Test
    fun staffServicesAreReadAndOnlyOverridesAreSent() = runTest {
        tokens.token = "t"
        reply(200, "staff_services_200.json")
        reply(200, "staff_services_put_200.json")
        val staffId = "01a24c51-68e3-790a-a6a3-a557af9cb73d"

        val settings = (source.staffServices(staffId) as ApiResult.Success).value
        val changed = settings.map {
            if (it.serviceId == "01a24c52-37aa-785a-a8a9-cbbb6d2149ab") it.copy(priceMinor = 45_000, durationMin = 55) else it
        }
        val saved = (source.setStaffServices(staffId, changed) as ApiResult.Success).value

        assertEquals("every live service", 7, settings.size)
        assertTrue(settings.all { it.isDefault })
        assertEquals(StaffServiceSetting("01a24c52-37aa-785a-a8a9-cbbb6d2149ab", true, 45_000, 55), saved.first { !it.isDefault })
        server.takeRequest()
        val put = server.takeRequest()
        assertEquals("/api/v1/staff/$staffId/services", put.url.encodedPath)
        val sent = NetworkJson.parseToJsonElement(put.body!!.utf8()).jsonObject["services"]!!.jsonArray
        assertEquals("default settings are not sent", 1, sent.size)
    }

    @Test
    fun weeklyTemplateWithSeveralIntervalsAndItsErrorsAreRead() = runTest {
        tokens.token = "t"
        reply(200, "schedule_templates_200.json")
        reply(422, "problem_422_schedule_intervals.json", "application/problem+json")
        reply(200, "schedule_template_put_200.json")
        val staffId = "01a24c51-68e3-790a-a6a3-a557af9cb73d"

        val current = (source.scheduleTemplates(staffId) as ApiResult.Success).value.single()
        val wrong = (source.setScheduleTemplate(staffId, null, current.intervals) as ApiResult.Failure).error
        val monday = listOf(
            ScheduleInterval(DayOfWeek.MONDAY, DayMinute.of(9), DayMinute.of(13)),
            ScheduleInterval(DayOfWeek.MONDAY, DayMinute.of(15), DayMinute.END_OF_DAY),
            ScheduleInterval(DayOfWeek.MONDAY, DayMinute.of(17), DayMinute.of(17, 30), IntervalKind.Break),
        )
        val versions = (source.setScheduleTemplate(staffId, LocalDate.of(2026, 12, 26), monday) as ApiResult.Success).value

        assertEquals(LocalDate.of(2026, 12, 6), current.validFrom)
        assertNull(current.validTo)
        assertEquals(DayMinute.of(9), current.intervalsOf(DayOfWeek.MONDAY).single().start)
        assertTrue("weekend is off", current.intervalsOf(DayOfWeek.SATURDAY).isEmpty())
        assertEquals(setOf("intervals.1", "intervals.3"), wrong.problem?.fieldErrors?.keys)
        assertEquals(2, versions.size)
        assertEquals("the version in force closes the day before", LocalDate.of(2026, 12, 25), versions.first().validTo)
        val next = versions.last()
        assertEquals(LocalDate.of(2026, 12, 26), next.validFrom)
        assertEquals(DayMinute.END_OF_DAY, next.intervalsOf(DayOfWeek.MONDAY).first { it.start == DayMinute.of(15) }.end)
        assertEquals(IntervalKind.Break, next.intervalsOf(DayOfWeek.MONDAY).last().kind)

        server.takeRequest()
        val first = NetworkJson.parseToJsonElement(server.takeRequest().body!!.utf8()).jsonObject
        assertNull("no valid_from — today", first["valid_from"])
        val put = NetworkJson.parseToJsonElement(server.takeRequest().body!!.utf8()).jsonObject
        assertEquals("2026-12-26", put["valid_from"]?.jsonPrimitive?.content)
        val sent = put["intervals"]!!.jsonArray.map { it.jsonObject }
        assertEquals("24:00", sent[1]["end"]?.jsonPrimitive?.content)
        assertEquals(1, sent[0]["weekday"]?.jsonPrimitive?.int)
        assertEquals("break", sent[2]["kind"]?.jsonPrimitive?.content)
    }

    @Test
    fun scheduleExceptionsAreReadCreatedChangedAndRefused() = runTest {
        tokens.token = "t"
        reply(201, "schedule_exception_201.json")
        reply(200, "schedule_exceptions_200.json")
        reply(200, "schedule_exception_update_200.json")
        reply(422, "problem_422_exception_past.json", "application/problem+json")
        val staffId = "01a24c51-68e3-790a-a6a3-a557af9cb73d"
        val from = LocalDate.of(2026, 12, 26)

        val draft = ScheduleExceptionDraft(
            dateFrom = from,
            dateTo = from.plusDays(2),
            mode = ExceptionMode.Replace,
            note = "Перевірка",
            intervals = listOf(
                ScheduleInterval(null, DayMinute.of(10), DayMinute.of(14)),
                ScheduleInterval(null, DayMinute.of(12), DayMinute.of(12, 30), IntervalKind.Break),
            ),
        )
        val created = (source.createScheduleException(staffId, draft) as ApiResult.Success).value
        val listed = (source.scheduleExceptions(staffId, LocalDate.of(2026, 12, 6), LocalDate.of(2027, 12, 6)) as ApiResult.Success).value
        val dayOff = ScheduleExceptionDraft(from, from, ExceptionMode.DayOff, null, draft.intervals)
        val changed = (source.updateScheduleException(staffId, created.id, created.version, dayOff) as ApiResult.Success).value
        val past = (source.createScheduleException(staffId, dayOff.copy(dateFrom = LocalDate.of(2026, 1, 5))) as ApiResult.Failure).error

        assertEquals(ExceptionMode.Replace, created.mode)
        assertEquals("Перевірка", created.note)
        assertEquals("manual", created.source)
        assertEquals(listOf(null, null), created.intervals.map { it.weekday })
        assertEquals(1L, created.version)
        assertEquals(created.id, listed.single().id)
        assertEquals(ExceptionMode.DayOff, changed.mode)
        assertNull(changed.note)
        assertTrue(changed.intervals.isEmpty())
        assertEquals(2L, changed.version)
        assertEquals(setOf("date_from"), past.problem?.fieldErrors?.keys)

        val post = NetworkJson.parseToJsonElement(server.takeRequest().body!!.utf8()).jsonObject
        assertEquals("replace", post["mode"]?.jsonPrimitive?.content)
        assertNull("every day of the period", post["intervals"]!!.jsonArray.first().jsonObject["weekday"])
        val list = server.takeRequest()
        assertEquals("2026-12-06", list.url.queryParameter("from"))
        val patch = server.takeRequest()
        assertEquals("1", patch.headers["If-Match"])
        val patchBody = NetworkJson.parseToJsonElement(patch.body!!.utf8()).jsonObject
        assertEquals("the note is removed explicitly", JsonNull, patchBody["note"])
        assertEquals("a day off has no rows", 0, patchBody["intervals"]!!.jsonArray.size)
    }

    @Test
    fun bookingRulesAndPeriodsAreReadAndSentWithExplicitNulls() = runTest {
        tokens.token = "t"
        reply(200, "booking_rules_200.json")
        reply(200, "booking_rules_200.json")
        reply(201, "booking_rules_period_201.json")
        reply(200, "booking_rules_periods_200.json")
        reply(200, "booking_rules_period_update_200.json")
        reply(422, "problem_422_period_overlap.json", "application/problem+json")
        reply(422, "problem_422_period_no_rules.json", "application/problem+json")

        val rules = (source.bookingRules() as ApiResult.Success).value
        (source.setBookingRules(rules) as ApiResult.Success).value
        val from = LocalDate.of(2027, 1, 5)
        val period = (
            source.createBookingRulesPeriod(from, LocalDate.of(2027, 1, 15), RuleOverrides(slotStepMinutes = 30, confirmationMode = ConfirmationMode.Manual))
                as ApiResult.Success
            ).value
        val periods = (source.bookingRulesPeriods() as ApiResult.Success).value
        val changed = (
            source.updateBookingRulesPeriod(period.id, period.version, from, null, RuleOverrides(minLeadMinutes = 120, compactionEnabled = false))
                as ApiResult.Success
            ).value
        val overlap = (source.createBookingRulesPeriod(from.plusDays(5), null, RuleOverrides(confirmationMode = ConfirmationMode.Manual)) as ApiResult.Failure).error
        val empty = (source.createBookingRulesPeriod(from.plusDays(5), null, RuleOverrides()) as ApiResult.Failure).error

        assertEquals(120, rules.minLeadMinutes)
        assertEquals(60, rules.horizonDays)
        assertNull("back to back", rules.slotStepMinutes)
        assertTrue(rules.compactionEnabled)
        assertEquals(3, rules.compactionSlots)
        assertEquals(ConfirmationMode.Auto, rules.confirmationMode)
        assertEquals(DayMinute.of(18), rules.reminderTime)
        assertEquals(30, period.rules.slotStepMinutes)
        assertEquals(ConfirmationMode.Manual, period.rules.confirmationMode)
        assertNull(period.rules.minLeadMinutes)
        assertEquals(period.id, periods.single().id)
        assertNull("open-ended", changed.dateTo)
        assertEquals(RuleOverrides(minLeadMinutes = 120, compactionEnabled = false), changed.rules)
        assertEquals(setOf("date_from"), overlap.problem?.fieldErrors?.keys)
        assertEquals(setOf("rules"), empty.problem?.fieldErrors?.keys)

        server.takeRequest()
        val put = NetworkJson.parseToJsonElement(server.takeRequest().body!!.utf8()).jsonObject
        assertEquals("the key is required even when null", JsonNull, put["slot_step_minutes"])
        assertNull("no version in the body", put["version"])
        assertEquals("18:00", put["reminder_time"]?.jsonPrimitive?.content)
        val post = NetworkJson.parseToJsonElement(server.takeRequest().body!!.utf8()).jsonObject
        assertEquals(JsonNull, post["min_lead_minutes"])
        assertEquals("manual", post["confirmation_mode"]?.jsonPrimitive?.content)
        server.takeRequest()
        val patch = server.takeRequest()
        assertEquals("1", patch.headers["If-Match"])
        val patchBody = NetworkJson.parseToJsonElement(patch.body!!.utf8()).jsonObject
        assertEquals("open end is sent as null", JsonNull, patchBody["date_to"])
        assertEquals(JsonNull, patchBody["confirmation_mode"])
    }

    @Test
    fun shareLinksWithAndWithoutContactsAreRead() = runTest {
        tokens.token = "t"
        reply(200, "tenant_share_200.json")
        reply(200, "tenant_share_contacts_200.json")
        reply(200, "tenant_share_telegram_200.json")

        val bare = (source.tenantShare() as ApiResult.Success).value
        val filled = (source.tenantShare() as ApiResult.Success).value
        val withBot = (source.tenantShare() as ApiResult.Success).value

        assertEquals("/api/v1/tenant/share", server.takeRequest().url.encodedPath)
        assertEquals("https://example.ua/demo/book?src=link", bare.bookingUrl)
        assertEquals("https://example.ua/demo/book?src=qr", bare.qrUrl)
        assertEquals("https://example.ua/demo/book?src=ig", bare.instagramBioUrl)
        assertEquals("https://example.ua/demo", bare.landingUrl)
        assertEquals("Онлайн-запис · Демо-майстер", bare.qrCaption)
        assertNull("no bot before stage 2", bare.telegram)
        assertNull(bare.instagram)
        assertNull(bare.viber)
        assertEquals(InstagramShare("https://instagram.com/demo.nails", "demo.nails"), filled.instagram)
        assertEquals(ViberShare("viber://chat?number=%2B380671234567"), filled.viber)
        assertNull(filled.telegram)
        assertEquals(TelegramShare("https://t.me/olena_nails_bot?startapp", "olena_nails_bot", true, "token_invalid"), withBot.telegram)
        assertTrue(withBot.telegram!!.hasProblem)
    }

    @Test
    fun realtimeTokenGivesTheHubAddressWithItsMatchers() = runTest {
        tokens.token = "t"
        reply(201, "realtime_token_201.json")

        val token = (source.realtimeToken() as ApiResult.Success).value

        val request = server.takeRequest()
        assertEquals("POST", request.method)
        assertEquals("/api/v1/realtime/token", request.url.encodedPath)
        assertEquals("Bearer t", request.headers["Authorization"])
        assertTrue(token.token.count { it == '.' } == 2)
        assertEquals(OffsetDateTime.parse("2026-12-06T22:08:35+02:00"), token.expiresAt)
        val hub = token.subscribeUrl.toHttpUrl()
        assertEquals("/.well-known/mercure", hub.encodedPath)
        assertTrue("own user topic", hub.queryParameter("match")!!.contains("/rt/t/"))
        assertTrue("the owner's masters by URL pattern", hub.queryParameter("match_urlpattern")!!.endsWith("/s/:staff"))
    }

    // Profile, landing, portfolio, statistics and credits (plan 1.4.5), recorded from a local server: README.md of the fixtures.

    @Test
    fun profileIsReadAndAPatchSendsOnlyTheChangesWithExplicitNulls() = runTest {
        tokens.token = "t"
        reply(200, "tenant_200.json")
        reply(200, "tenant_update_200.json")
        reply(422, "problem_422_slug_taken.json", "application/problem+json")
        reply(422, "problem_422_profile_fields.json", "application/problem+json")

        val bare = (source.tenantProfile() as ApiResult.Success).value
        val updated = (
            source.updateTenantProfile(
                bare.version,
                TenantProfileChanges(
                    city = Patch("Київ"),
                    address = Patch("вул. Хрещатик, 1"),
                    addressPrecision = AddressPrecision.District,
                    phonePublic = Patch("0441234567"),
                    instagramUsername = Patch("@Demo.Nails"),
                    viberUrl = Patch(null),
                ),
            ) as ApiResult.Success
            ).value
        val slugTaken = (source.updateTenantProfile(2, TenantProfileChanges(slug = "Demo-Studio")) as ApiResult.Failure).error
        val fields = (source.updateTenantProfile(2, TenantProfileChanges(name = " ")) as ApiResult.Failure).error

        assertEquals("/api/v1/tenant", server.takeRequest().url.encodedPath)
        assertEquals("demo", bare.slug)
        assertEquals("Демо-майстер", bare.name)
        assertNull(bare.city)
        assertEquals(AddressPrecision.Exact, bare.addressPrecision)
        assertEquals(TenantContacts(), bare.contacts)
        val patch = server.takeRequest()
        assertEquals("PATCH", patch.method)
        assertEquals("1", patch.headers["If-Match"])
        val body = NetworkJson.parseToJsonElement(patch.body!!.utf8()).jsonObject
        assertEquals(setOf("city", "address", "address_precision", "contacts"), body.keys)
        assertEquals("district", body["address_precision"]?.jsonPrimitive?.content)
        val contacts = body["contacts"]!!.jsonObject
        assertEquals("0441234567", contacts["phone_public"]?.jsonPrimitive?.content)
        assertEquals("a cleared contact is an explicit null", JsonNull, contacts["viber_url"])
        assertEquals("+380441234567", updated.contacts.phonePublic)
        assertEquals("demo.nails", updated.contacts.instagramUsername)
        assertEquals(AddressPrecision.District, updated.addressPrecision)
        assertEquals(2L, updated.version)
        val slugBody = NetworkJson.parseToJsonElement(server.takeRequest().body!!.utf8()).jsonObject
        assertEquals("demo-studio", slugBody["slug"]?.jsonPrimitive?.content)
        assertEquals(listOf("Ця адреса вже зайнята. Оберіть іншу."), slugTaken.problem?.fieldErrors?.get("slug"))
        assertTrue(fields.problem!!.fieldErrors.keys.containsAll(listOf("name", "contacts.instagram_username", "contacts.viber_url")))
    }

    @Test
    fun landingDraftPhotosAndPublicationAreRead() = runTest {
        tokens.token = "t"
        reply(200, "landing_200.json")
        reply(200, "landing_update_200.json")
        reply(201, "landing_photo_201.json")
        reply(200, "landing_publish_200.json")
        reply(422, "problem_422_landing.json", "application/problem+json")
        reply(422, "problem_422_photo.json", "application/problem+json")

        val fresh = (source.landing() as ApiResult.Success).value
        val draft = fresh.draft.copy(
            accentColor = "teal",
            headline = "Манікюр і педикюр на Подолі",
            about = null,
            contacts = fresh.draft.contacts.reversed(),
            blocks = fresh.draft.blocks + (LandingBlock.Portfolio to false),
            indexable = false,
        )
        val saved = (source.updateLanding(draft) as ApiResult.Success).value
        val withPhoto = (source.setLandingPhoto(LandingPhotoSlot.Hero, PhotoUpload(byteArrayOf(-1, -40, -1), "image/jpeg", "photo.jpg")) as ApiResult.Success).value
        val published = (source.publishLanding() as ApiResult.Success).value
        val refused = (source.updateLanding(draft.copy(accentColor = "#ffff00")) as ApiResult.Failure).error
        val badPhoto = (source.setLandingPhoto(LandingPhotoSlot.Avatar, PhotoUpload(byteArrayOf(1), "image/jpeg", "photo.jpg")) as ApiResult.Failure).error

        assertEquals("/api/v1/tenant/landing", server.takeRequest().url.encodedPath)
        assertEquals("https://example.ua/demo", fresh.url)
        assertEquals("violet", fresh.draft.accentColor)
        assertEquals(8, fresh.accentPresets.size)
        assertEquals(AccentPreset("teal", "#0e7c7b"), fresh.accentPresets.first { it.key == "teal" })
        assertNull("never published", fresh.publishedAt)
        assertEquals(LandingContactKind.entries, fresh.draft.contacts.map { it.kind })
        assertTrue("nothing filled in the bare profile", fresh.draft.contacts.none { it.filled })
        assertTrue(fresh.draft.services.isNotEmpty())
        assertTrue(LandingBlock.entries.all { fresh.draft.isShown(it) })

        val put = server.takeRequest()
        assertEquals("PUT", put.method)
        val body = NetworkJson.parseToJsonElement(put.body!!.utf8()).jsonObject
        assertEquals("the whole editable part", setOf("accent_color", "headline", "about", "contacts", "services", "blocks", "indexable"), body.keys)
        assertEquals("no text is an explicit null", JsonNull, body["about"])
        assertEquals("viber", body["contacts"]!!.jsonArray.first().jsonObject["kind"]?.jsonPrimitive?.content)
        assertEquals("false", body["blocks"]!!.jsonObject["portfolio"]?.jsonPrimitive?.content)
        assertEquals("teal", saved.draft.accentColor)
        assertEquals("Манікюр і педикюр на Подолі", saved.draft.headline)
        assertTrue(saved.hasUnpublishedChanges)

        val upload = server.takeRequest()
        assertEquals("/api/v1/tenant/landing/photos/hero", upload.url.encodedPath)
        assertTrue(upload.headers["Content-Type"]!!.startsWith("multipart/form-data"))
        val multipart = upload.body!!.utf8()
        assertTrue("the part is called photo", multipart.contains("name=\"photo\"; filename=\"photo.jpg\""))
        assertTrue(multipart.contains("Content-Type: image/jpeg"))
        assertEquals(PhotoStatus.Processing, withPhoto.hero?.status)
        assertNull(withPhoto.hero?.url)

        assertEquals("/api/v1/tenant/landing/publish", server.takeRequest().url.encodedPath)
        assertEquals(OffsetDateTime.parse("2026-12-06T21:09:38+02:00"), published.publishedAt)
        assertEquals(false, published.hasUnpublishedChanges)
        assertEquals(PhotoStatus.Ready, published.hero?.status)
        assertEquals("https://example.ua/media/l/269t6tsXK972Dillxb4ti6g4-320.webp", published.hero?.thumbnailUrl)
        assertTrue(refused.problem!!.fieldErrors.containsKey("accent_color"))
        assertTrue(badPhoto.problem!!.fieldErrors.containsKey("photo"))
    }

    @Test
    fun portfolioPhotosCaptionsAndOrderAreRead() = runTest {
        tokens.token = "t"
        reply(201, "portfolio_create_201.json")
        reply(200, "portfolio_200.json")
        reply(200, "portfolio_update_200.json")
        reply(200, "portfolio_order_200.json")
        server.enqueue(MockResponse(code = 204))

        val added = (source.addPortfolioItem(PhotoUpload(byteArrayOf(1, 2), "image/jpeg", "photo.jpg"), " Нюдовий манікюр ") as ApiResult.Success).value
        val items = (source.portfolio() as ApiResult.Success).value
        val captioned = (source.updatePortfolioCaption(items.first().id, 1, "Френч") as ApiResult.Success).value
        val reordered = (source.reorderPortfolio(items.map { it.id }.reversed()) as ApiResult.Success).value
        val deleted = source.deletePortfolioItem(items.last().id)

        val create = server.takeRequest()
        assertEquals("/api/v1/portfolio", create.url.encodedPath)
        val multipart = create.body!!.utf8()
        assertTrue(multipart.contains("name=\"photo\"; filename=\"photo.jpg\""))
        assertTrue("the caption is a part of its own, trimmed", multipart.contains("name=\"caption\"") && multipart.contains("Нюдовий манікюр\r\n"))
        assertEquals(PhotoStatus.Processing, added.status)
        assertEquals("Нюдовий манікюр", added.caption)
        server.takeRequest()
        assertEquals(2, items.size)
        assertEquals(listOf(0, 1), items.map { it.position })
        assertEquals(PhotoStatus.Ready, items.first().status)
        assertEquals("https://example.ua/media/l/YJ12eBm5HxqyFPaE1lI9Wjmz-320.webp", items.first().thumbnailUrl)
        val patch = server.takeRequest()
        assertEquals("1", patch.headers["If-Match"])
        assertEquals("Френч", NetworkJson.parseToJsonElement(patch.body!!.utf8()).jsonObject["caption"]?.jsonPrimitive?.content)
        assertEquals(2L, captioned.version)
        val order = server.takeRequest()
        assertEquals(items.map { it.id }.reversed(), NetworkJson.parseToJsonElement(order.body!!.utf8()).jsonObject["ids"]!!.jsonArray.map { it.jsonPrimitive.content })
        assertEquals(items.map { it.id }.reversed(), reordered.map { it.id })
        assertEquals("DELETE", server.takeRequest().method)
        assertTrue(deleted is ApiResult.Success)
    }

    @Test
    fun statisticsKeepQrLinkAndInstagramApartAndCreditsArePercentOnly() = runTest {
        tokens.token = "t"
        reply(200, "stats_summary_200.json")
        reply(200, "usage_200.json")

        val stats = (source.statsSummary(LocalDate.of(2026, 11, 6), LocalDate.of(2027, 1, 20), null) as ApiResult.Success).value
        val usage = (source.usage() as ApiResult.Success).value

        val request = server.takeRequest()
        assertEquals("/api/v1/stats/summary", request.url.encodedPath)
        assertEquals("2026-11-06", request.url.queryParameter("from"))
        assertEquals("2027-01-20", request.url.queryParameter("to"))
        assertNull("no staff for the whole studio", request.url.queryParameter("staff"))
        assertEquals(22, stats.appointments.total)
        assertEquals(1, stats.appointments.noShow)
        assertEquals(3, stats.cancellations.byStaff)
        assertEquals(Money(72_500, "UAH"), stats.revenue)
        assertEquals(Money(72_500, "UAH"), stats.averageCheck)
        assertEquals(ServiceKind.Main, stats.topServices.single().kind)
        val web = stats.sources.filter { it.source == AppointmentSource.Web }
        assertEquals("qr, link and ig are separate rows", setOf(null, "qr", "link", "ig"), web.map { it.referralSrc }.toSet())
        assertEquals(stats.appointments.total, stats.sources.sumOf { it.appointments })
        assertEquals(12, stats.clients.new)
        assertEquals("/api/v1/usage", server.takeRequest().url.encodedPath)
        assertEquals(CreditUsage(100, CreditState.Ok, LocalDate.of(2026, 12, 31), aiDailyLimitReached = false), usage)
    }

    @Test
    fun theMastersOfAStudioAreReadChangedAndRefused() = runTest {
        tokens.token = "t"
        reply(200, "staff_200.json")
        reply(200, "staff_update_200.json")
        reply(422, "problem_422_staff_is_active.json", "application/problem+json")

        val staff = (source.staff() as ApiResult.Success).value
        val maria = staff[1]
        val changed = (source.updateStaff(maria.id, maria.version, StaffChanges(color = Patch("#2a62b8"), isBookable = false)) as ApiResult.Success).value
        val self = (source.updateStaff(staff[0].id, staff[0].version, StaffChanges(isActive = false)) as ApiResult.Failure).error

        assertEquals("/api/v1/staff", server.takeRequest().url.encodedPath)
        assertEquals(listOf("Олена", "Марія"), staff.map { it.displayName })
        assertEquals(listOf(0, 1), staff.map { it.position })
        assertTrue(staff.all { it.isActive && it.isBookable && it.hasAccount && it.color == null })
        val patch = server.takeRequest()
        assertEquals("/api/v1/staff/${maria.id}", patch.url.encodedPath)
        assertEquals("1", patch.headers[HEADER_IF_MATCH])
        assertEquals("""{"color":"#2a62b8","is_bookable":false}""", patch.body!!.utf8())
        assertEquals("#2a62b8", changed.color)
        assertEquals(false, changed.isBookable)
        assertEquals(2L, changed.version)
        assertEquals(ProblemCode.VALIDATION_FAILED, self.problemCode)
        assertEquals(listOf("Себе вимкнути не можна."), self.problem?.fieldErrors?.get("is_active"))
    }

    @Test
    fun theModeOfTheTenantChangesAndSoloWithSeveralMastersIsRefused() = runTest {
        tokens.token = "t"
        reply(200, "tenant_mode_200.json")
        reply(422, "problem_422_mode_solo.json", "application/problem+json")

        val studio = (source.updateTenantProfile(1, TenantProfileChanges(mode = TenantMode.Studio)) as ApiResult.Success).value
        val solo = (source.updateTenantProfile(4, TenantProfileChanges(mode = TenantMode.Solo)) as ApiResult.Failure).error

        assertEquals("""{"mode":"studio"}""", server.takeRequest().body!!.utf8())
        assertEquals(TenantMode.Studio, studio.mode)
        assertEquals(2L, studio.version)
        assertEquals("""{"mode":"solo"}""", server.takeRequest().body!!.utf8())
        assertEquals(
            listOf("У студії кілька активних майстрів. Щоб перейти в режим «Соло», залиште одного."),
            solo.problem?.fieldErrors?.get("mode"),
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
