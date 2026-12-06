package ua.nails.core.network

import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import okhttp3.Headers.Companion.headersOf
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import ua.nails.core.model.TenantProfileChanges
import ua.nails.core.model.StaffDetails
import ua.nails.core.model.StaffChanges
import ua.nails.core.model.Patch
import ua.nails.core.model.AppointmentAction
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.CancelReason
import ua.nails.core.model.ClientChanges
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.MembershipRole
import ua.nails.core.model.NewAppointment
import ua.nails.core.model.Reschedule
import ua.nails.core.model.Money
import ua.nails.core.model.TenantMode

class MasterNetworkDataSourceTest {
    private lateinit var server: MockWebServer
    private val tokens = FakeTokens()
    private val status = DefaultServerStatus()
    private lateinit var source: MasterNetworkDataSource

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
        source = sourceFor(server.url("/").toString())
    }

    @After
    fun tearDown() = server.close()

    private fun sourceFor(baseUrl: String): MasterNetworkDataSource {
        val config = NetworkConfig(baseUrl = baseUrl, appVersionCode = 42)
        val client = createOkHttpClient(config, tokens, extraInterceptors = emptyList(), serverStatus = status)
        return RetrofitMasterNetworkDataSource(createMasterApi(config, client), NetworkJson)
    }

    @Test
    fun calendarOfAStudioOwnerKeepsEveryMasterAndToleratesNewFields() = runTest {
        tokens.token = "1|abc"
        server.enqueue(
            json(
                200,
                """
                {"data":{"from":"2026-12-07","to":"2026-12-07","timezone":"Europe/Kyiv","calendar_version":12,
                  "free_windows":[],
                  "days":[{"date":"2026-12-07","staff":[
                    {"staff_id":"s1","work_intervals":[],"breaks":[],"appointments":[
                      {"id":"a1","status":"pending","starts_at":"2026-12-07T12:00:00+02:00","ends_at":"2026-12-07T13:00:00+02:00",
                       "buffer_before_min":5,"buffer_after_min":10,"client_name":" ","service_names":["Педикюр"," "],"price":1}]},
                    {"staff_id":"s2","work_intervals":[{"start":"2026-12-07T09:00:00+02:00","end":"2026-12-07T18:00:00+02:00"}],
                     "breaks":[],"appointments":[
                      {"id":"a2","status":"no_show","starts_at":"2026-12-07T09:00:00+02:00","ends_at":"2026-12-07T10:00:00+02:00",
                       "buffer_before_min":0,"buffer_after_min":0,"client_name":"Олена","service_names":["Манікюр"]}]}
                  ]}]}}
                """.trimIndent(),
            ),
        )
        val day = LocalDate.of(2026, 12, 7)

        val calendar = (source.calendar(day, day) as ApiResult.Success).value

        assertEquals(12L, calendar.calendarVersion)
        val only = calendar.days.single()
        assertEquals(listOf("s1", "s2"), only.staff.map { it.staffId })
        assertEquals("all masters, by start", listOf("a2", "a1"), only.appointments.map { it.id })
        val pending = only.appointments[1]
        assertEquals("s1", pending.staffId)
        assertEquals(AppointmentStatus.Pending, pending.status)
        assertNull("blank client name is no name", pending.clientName)
        assertEquals(listOf("Педикюр"), pending.serviceNames)
        assertEquals(5, pending.bufferBeforeMin)
        assertEquals(AppointmentStatus.NoShow, only.appointments[0].status)
    }

    @Test(expected = IllegalArgumentException::class)
    fun calendarRefusesRangesTheServerRejects() = runTest {
        source.calendar(LocalDate.of(2026, 12, 1), LocalDate.of(2027, 1, 12))
    }

    @Test
    fun serverStatusFollowsAnswersAndFailures() = runTest {
        server.enqueue(MockResponse(code = 502, headers = headersOf("Content-Type", "text/html"), body = "<html>Bad gateway</html>"))
        server.enqueue(problem(500, """{"status":500,"code":"server_error"}"""))

        source.me()
        assertEquals("Cloudflare could not reach the origin", false, status.reachable.value)
        source.me()
        assertEquals("any answer of the server itself", true, status.reachable.value)

        val url = server.url("/").toString()
        server.close()
        sourceFor(url).me()
        assertEquals(false, status.reachable.value)
        status.assumeReachable()
        assertEquals(true, status.reachable.value)
        assertNull(status.updateRequired.value)
    }

    @Test
    fun cancelledCallDoesNotMarkTheServerUnreachable() = runTest {
        server.enqueue(MockResponse(code = 200, headers = headersOf("Content-Type", "application/json"), body = "{}"))
        val call = createOkHttpClient(
            NetworkConfig(server.url("/").toString(), 1),
            tokens,
            extraInterceptors = emptyList(),
            serverStatus = status,
        ).newCall(okhttp3.Request.Builder().url(server.url("/api/v1/me")).build())
        call.cancel()

        assertTrue(runCatching { call.execute() }.isFailure)
        assertEquals(true, status.reachable.value)
    }

    @Test
    fun updateRequiredWithoutMinimumIsStillRecorded() = runTest {
        server.enqueue(problem(426, """{"status":426,"code":"app_update_required"}"""))

        assertTrue((source.me() as ApiResult.Failure).error is ApiError.UpdateRequired)
        assertEquals(UpdateRequired(minAppVersion = null), status.updateRequired.value)
    }

    private fun json(code: Int, body: String, vararg headers: String) = MockResponse(
        code = code,
        headers = headersOf("Content-Type", "application/json", *headers),
        body = body,
    )

    private fun problem(code: Int, body: String, vararg headers: String) = MockResponse(
        code = code,
        headers = headersOf("Content-Type", "application/problem+json", *headers),
        body = body,
    )

    @Test
    fun issueTokenPostsJsonWithAppVersionAndParsesWrappedResponse() = runTest {
        server.enqueue(json(201, """{"data":{"token":"1|abc","expires_at":"2027-03-06T12:00:00+02:00"}}"""))

        val result = source.issueToken("+380671234567", "123456", "device-1", "Google Pixel 8")

        val token = (result as ApiResult.Success).value
        assertEquals("1|abc", token.token)
        assertEquals(OffsetDateTime.parse("2027-03-06T12:00:00+02:00"), token.expiresAt)
        val request = server.takeRequest()
        assertEquals("POST", request.method)
        assertEquals("/api/v1/auth/token", request.url.encodedPath)
        assertEquals("42", request.headers[HEADER_APP_VERSION])
        assertEquals("application/json", request.headers["Accept"])
        assertNull("no token before login", request.headers[HEADER_AUTHORIZATION])
        val body = Json.parseToJsonElement(request.body!!.utf8()).jsonObject
        assertEquals("+380671234567", body["phone"]!!.jsonPrimitive.content)
        assertEquals("123456", body["code"]!!.jsonPrimitive.content)
        assertEquals("device-1", body["device_id"]!!.jsonPrimitive.content)
        assertEquals("Google Pixel 8", body["device_name"]!!.jsonPrimitive.content)
        assertTrue("tenant_id is omitted when null", "tenant_id" !in body)
    }

    @Test
    fun issueTokenAcceptsUnwrappedResponse() = runTest {
        server.enqueue(json(200, """{"token":"2|xyz","expires_at":null,"unknown_field":true}"""))

        val token = (source.issueToken("+380671234567", "123456", "d", "n") as ApiResult.Success).value

        assertEquals("2|xyz", token.token)
        assertNull(token.expiresAt)
    }

    @Test
    fun meSendsBearerTokenAndMapsProfile() = runTest {
        tokens.token = "1|abc"
        server.enqueue(
            json(
                200,
                """
                {"data":{
                  "user":{"id":"u1","name":"Олена","phone":"+380671234567"},
                  "tenant":{"id":"t1","name":"Студія","slug":"olena","mode":"studio","timezone":"Europe/Kyiv"},
                  "role":"owner",
                  "staff":[{"id":"s1","display_name":"Олена"},{"id":"s2","display_name":"Ірина"}]
                }}
                """.trimIndent(),
            ),
        )

        val me = (source.me() as ApiResult.Success).value

        assertEquals("Bearer 1|abc", server.takeRequest().headers[HEADER_AUTHORIZATION])
        assertEquals("Олена", me.userName)
        assertEquals(TenantMode.Studio, me.tenantMode)
        assertEquals(MembershipRole.Owner, me.role)
        assertEquals(ZoneId.of("Europe/Kyiv"), me.timeZone)
        assertEquals(listOf("Олена", "Ірина"), me.staff.map { it.displayName })
    }

    @Test
    fun appointmentsSendDateRangeFollowCursorAndMapFields() = runTest {
        tokens.token = "1|abc"
        server.enqueue(
            json(
                200,
                """
                {"data":[{
                  "id":"a2","status":"pending",
                  "starts_at":"2026-12-07T13:00:00+02:00","ends_at":"2026-12-07T14:00:00+02:00",
                  "client":null,"client_name_snapshot":"Ірина",
                  "items":[{"name":"Педикюр","kind":"main","duration_min":60,"price_amount":50000}],
                  "total_price_amount":50000,"currency":"UAH"
                }],
                "meta":{"next_cursor":"c2","per_page":1}}
                """.trimIndent(),
            ),
        )
        server.enqueue(
            json(
                200,
                """
                {"data":[{
                  "id":10,"status":"brand_new_status",
                  "starts_at":"2026-12-07T08:00:00Z","ends_at":"2026-12-07T09:30:00Z",
                  "client":{"id":"c1","display_name":"Олена","phone":"+380671234567"},
                  "items":[{"name":"Манікюр"},{"name":" "}],
                  "client_comment":"  "
                }],
                "meta":{"next_cursor":null}}
                """.trimIndent(),
            ),
        )

        val list = (source.appointments(LocalDate.of(2026, 12, 7), LocalDate.of(2026, 12, 7)) as ApiResult.Success).value

        val first = server.takeRequest()
        assertEquals("/api/v1/appointments", first.url.encodedPath)
        assertEquals("2026-12-07", first.url.queryParameter("from"))
        assertEquals("2026-12-07", first.url.queryParameter("to"))
        assertNull(first.url.queryParameter("cursor"))
        assertEquals("c2", server.takeRequest().url.queryParameter("cursor"))

        assertEquals("sorted by start", listOf("10", "a2"), list.map { it.id })
        val olena = list[0]
        assertEquals(AppointmentStatus.Unknown, olena.status)
        assertEquals("Олена", olena.clientName)
        assertEquals(listOf("Манікюр"), olena.services)
        assertNull(olena.totalPrice)
        assertNull(olena.clientComment)
        val iryna = list[1]
        assertEquals(AppointmentStatus.Pending, iryna.status)
        assertEquals("Ірина", iryna.clientName)
        assertEquals(Money(50_000, "UAH"), iryna.totalPrice)
    }

    @Test
    fun validationProblemKeepsCodeAndFieldErrors() = runTest {
        server.enqueue(
            problem(
                422,
                """{"type":"about:blank","title":"Неправильний код","status":422,"code":"validation_failed",
                   "errors":{"code":["Код недійсний"],"phone":"Невірний номер"}}""",
            ),
        )

        val error = (source.issueToken("+380671234567", "000000", "d", "n") as ApiResult.Failure).error

        error as ApiError.Http
        assertEquals(422, error.status)
        val problem = error.problem!!
        assertEquals("validation_failed", problem.code)
        assertEquals(listOf("Код недійсний"), problem.fieldErrors["code"])
        assertEquals(listOf("Невірний номер"), problem.fieldErrors["phone"])
    }

    @Test
    fun unauthorizedEndsTheSessionOfThatToken() = runTest {
        tokens.token = "1|expired"
        server.enqueue(problem(401, """{"title":"Unauthenticated.","status":401}"""))

        val error = (source.me() as ApiResult.Failure).error

        assertTrue(error is ApiError.Unauthorized)
        assertEquals(listOf("1|expired"), tokens.unauthorized)
    }

    @Test
    fun unauthorizedWithoutTokenDoesNotTouchSession() = runTest {
        server.enqueue(problem(401, """{"title":"Unauthenticated.","status":401}"""))

        assertTrue((source.me() as ApiResult.Failure).error is ApiError.Unauthorized)
        assertTrue(tokens.unauthorized.isEmpty())
    }

    @Test
    fun upgradeRequiredByStatusOrCode() = runTest {
        server.enqueue(problem(426, """{"title":"Upgrade Required","status":426,"code":"app_update_required"}"""))
        server.enqueue(problem(400, """{"status":400,"code":"app_update_required"}"""))

        assertTrue((source.me() as ApiResult.Failure).error is ApiError.UpdateRequired)
        assertTrue((source.me() as ApiResult.Failure).error is ApiError.UpdateRequired)
    }

    @Test
    fun rateLimitReadsRetryAfter() = runTest {
        server.enqueue(problem(429, """{"title":"Too Many Attempts.","status":429}""", "Retry-After", "60"))

        val error = (source.issueToken("+380671234567", "123456", "d", "n") as ApiResult.Failure).error

        assertEquals(60L, (error as ApiError.RateLimited).retryAfterSeconds)
    }

    @Test
    fun htmlErrorPageGivesHttpErrorWithoutProblem() = runTest {
        server.enqueue(MockResponse(code = 502, headers = headersOf("Content-Type", "text/html"), body = "<html>Bad gateway</html>"))

        val error = (source.me() as ApiResult.Failure).error

        assertEquals(502, (error as ApiError.Http).status)
        assertNull(error.problem)
    }

    @Test
    fun malformedJsonGivesUnexpected() = runTest {
        server.enqueue(json(200, """{"data":{"user":"""))
        server.enqueue(json(200, """{"data":[{"id":"x","starts_at":"not a date","ends_at":"2026-12-07T09:30:00Z"}]}"""))

        assertTrue((source.me() as ApiResult.Failure).error is ApiError.Unexpected)
        val range = LocalDate.of(2026, 12, 7)
        assertTrue((source.appointments(range, range) as ApiResult.Failure).error is ApiError.Unexpected)
    }

    @Test
    fun repeatedCursorIsRejectedInsteadOfLoopingForever() = runTest {
        repeat(2) { server.enqueue(json(200, """{"data":[],"meta":{"next_cursor":"same"}}""")) }
        val range = LocalDate.of(2026, 12, 7)

        assertTrue((source.appointments(range, range) as ApiResult.Failure).error is ApiError.Unexpected)
    }

    @Test
    fun logoutAcceptsNoContent() = runTest {
        tokens.token = "1|abc"
        server.enqueue(MockResponse(code = 204))

        assertEquals(ApiResult.Success(Unit), source.logout())
        val request = server.takeRequest()
        assertEquals("/api/v1/auth/logout", request.url.encodedPath)
        assertEquals("Bearer 1|abc", request.headers[HEADER_AUTHORIZATION])
    }

    @Test
    fun connectionFailureGivesNetworkError() = runTest {
        val url = server.url("/").toString()
        server.close()

        val error = (sourceFor(url).me() as ApiResult.Failure).error

        assertTrue(error.toString(), error is ApiError.Network)
    }

    @Test
    fun filteredAppointmentsSendStatusesStaffAndPageSize() = runTest {
        tokens.token = "1|abc"
        server.enqueue(json(200, """{"data":[],"meta":{"next_cursor":null}}"""))

        source.appointments(
            LocalDate.of(2026, 11, 6),
            LocalDate.of(2027, 11, 6),
            setOf(AppointmentStatus.Pending, AppointmentStatus.Confirmed, AppointmentStatus.Unknown),
            staffId = "s2",
        )

        val url = server.takeRequest().url
        assertEquals(listOf("confirmed", "pending"), url.queryParameterValues("status[]"))
        assertEquals("s2", url.queryParameter("staff"))
        assertEquals("100", url.queryParameter("per_page"))
    }

    @Test(expected = IllegalArgumentException::class)
    fun appointmentsRefuseMoreThanTheServerLimit() = runTest {
        source.appointments(LocalDate.of(2026, 11, 6), LocalDate.of(2027, 11, 7))
    }

    @Test
    fun bookingSendsTheKeyAndOnlyGivenFields() = runTest {
        tokens.token = "1|abc"
        server.enqueue(json(201, APPOINTMENT))
        server.enqueue(json(201, APPOINTMENT))
        val start = OffsetDateTime.parse("2026-12-08T10:15:00+02:00")
        val base = NewAppointment(
            client = ClientChoice.New("Лена", null),
            serviceId = "svc",
            addonIds = emptyList(),
            staffId = null,
            start = start,
            outsideHours = false,
            notifyClient = false,
            staffNote = null,
        )

        source.createAppointment(base, "key-1")
        source.createAppointment(
            base.copy(client = ClientChoice.Existing("c1", "Олена", null), addonIds = listOf("a1"), staffId = "s2", outsideHours = true, staffNote = "Дизайн"),
            "key-2",
        )

        val first = server.takeRequest()
        assertEquals("/api/v1/appointments", first.url.encodedPath)
        assertEquals("key-1", first.headers[HEADER_IDEMPOTENCY_KEY])
        val body = Json.parseToJsonElement(first.body!!.utf8()).jsonObject
        assertEquals(setOf("client", "service_id", "start", "notify_client"), body.keys)
        assertEquals("Лена", body["client"]!!.jsonObject["name"]!!.jsonPrimitive.content)
        assertTrue("no phone", "phone" !in body["client"]!!.jsonObject)
        assertEquals("2026-12-08T10:15:00+02:00", body["start"]!!.jsonPrimitive.content)
        assertEquals("false", body["notify_client"]!!.jsonPrimitive.content)
        val second = Json.parseToJsonElement(server.takeRequest().body!!.utf8()).jsonObject
        assertEquals(setOf("client_id", "service_id", "addon_ids", "staff_id", "start", "outside_hours", "notify_client", "staff_note"), second.keys)
        assertEquals("true", second["outside_hours"]!!.jsonPrimitive.content)
    }

    @Test
    fun actionsSendTheVersionWhenKnownAndTheirBodies() = runTest {
        tokens.token = "1|abc"
        repeat(6) { server.enqueue(json(200, APPOINTMENT)) }

        source.appointmentAction("a1", AppointmentAction.Confirm(notifyClient = true), version = 3)
        source.appointmentAction("a1", AppointmentAction.Cancel(CancelReason.MasterUnavailable, notifyClient = false), version = 4)
        source.appointmentAction("a1", AppointmentAction.Complete(finalPriceMinor = 70_000), version = null)
        source.appointmentAction("a1", AppointmentAction.NoShow, version = 5)
        source.appointmentAction("a1", AppointmentAction.Decline(notifyClient = true), version = 6)
        source.reschedule(
            "a1",
            Reschedule(OffsetDateTime.parse("2026-12-09T12:00:00+02:00"), staffId = null, serviceId = "svc2", addonIds = emptyList(), outsideHours = false, notifyClient = true),
            version = 7,
        )

        val confirm = server.takeRequest()
        assertEquals("/api/v1/appointments/a1/confirm", confirm.url.encodedPath)
        assertEquals("3", confirm.headers[HEADER_IF_MATCH])
        assertEquals("""{"notify_client":true}""", confirm.body!!.utf8())
        val cancel = server.takeRequest()
        assertEquals("/api/v1/appointments/a1/cancel", cancel.url.encodedPath)
        assertEquals("""{"reason":"master_unavailable","notify_client":false}""", cancel.body!!.utf8())
        val complete = server.takeRequest()
        assertNull("no version — no If-Match", complete.headers[HEADER_IF_MATCH])
        assertEquals("""{"final_price_amount":70000}""", complete.body!!.utf8())
        val noShow = server.takeRequest()
        assertEquals("/api/v1/appointments/a1/no-show", noShow.url.encodedPath)
        assertEquals("POST", noShow.method)
        assertEquals("/api/v1/appointments/a1/decline", server.takeRequest().url.encodedPath)
        val move = server.takeRequest()
        assertEquals("/api/v1/appointments/a1/reschedule", move.url.encodedPath)
        val moveBody = Json.parseToJsonElement(move.body!!.utf8()).jsonObject
        assertEquals("another service replaces the add-ons, even with none", "[]", moveBody["addon_ids"].toString())
        assertTrue("same master is not sent", "staff_id" !in moveBody)
    }

    @Test
    fun noteRemovalSendsAnEmptyStringWithIfMatch() = runTest {
        tokens.token = "1|abc"
        server.enqueue(json(200, APPOINTMENT))
        server.enqueue(json(200, APPOINTMENT))

        source.updateStaffNote("a1", version = 2, note = null)
        source.updateFinalPrice("a1", version = 3, amountMinor = 65_050)

        val note = server.takeRequest()
        assertEquals("PATCH", note.method)
        assertEquals("2", note.headers[HEADER_IF_MATCH])
        assertEquals("""{"staff_note":""}""", note.body!!.utf8())
        assertEquals("""{"final_price_amount":65050}""", server.takeRequest().body!!.utf8())
    }

    @Test
    fun availabilitySendsAddonsAndStaff() = runTest {
        tokens.token = "1|abc"
        server.enqueue(json(200, """{"data":{"service_id":"svc","staff_id":null,"timezone":"Europe/Kyiv","currency":"UAH","staff":[],"days":[]}}"""))
        val date = LocalDate.of(2026, 12, 8)

        source.staffAvailability("svc", listOf("a1", "a2"), MasterNetworkDataSource.STAFF_ANY, date, date)

        val url = server.takeRequest().url
        assertEquals(listOf("a1", "a2"), url.queryParameterValues("addons[]"))
        assertEquals("any", url.queryParameter("staff"))
        assertEquals("svc", url.queryParameter("service"))
        assertNull("no exclusion for a new appointment", url.queryParameter("exclude_appointment_id"))
    }

    @Test
    fun availabilityForARescheduleLeavesTheAppointmentOutOfTheBusyTime() = runTest {
        tokens.token = "1|abc"
        server.enqueue(json(200, """{"data":{"service_id":"svc","staff_id":null,"timezone":"Europe/Kyiv","currency":"UAH","staff":[],"days":[]}}"""))
        val date = LocalDate.of(2026, 12, 8)

        source.staffAvailability("svc", emptyList(), null, date, date, excludeAppointmentId = "01a24bee-66ae-72d0-a6d7-227417f06353")

        assertEquals("01a24bee-66ae-72d0-a6d7-227417f06353", server.takeRequest().url.queryParameter("exclude_appointment_id"))
    }

    @Test
    fun clientListSendsTheBlacklistFlagAndNoCursorWithASearch() = runTest {
        tokens.token = "1|abc"
        val page = """{"data":[$CLIENT],"meta":{"next_cursor":"next"}}"""
        server.enqueue(json(200, page))
        server.enqueue(json(200, page))

        val all = (source.clients(null, blockedOnly = true, cursor = "c1", pageSize = 50) as ApiResult.Success).value
        val search = (source.clients(" 0671 ", blockedOnly = false, cursor = "c1", pageSize = 50) as ApiResult.Success).value

        val first = server.takeRequest().url
        assertEquals("1", first.queryParameter("blocked"))
        assertEquals("c1", first.queryParameter("cursor"))
        assertNull(first.queryParameter("q"))
        assertEquals("next", all.nextCursor)
        val second = server.takeRequest().url
        assertEquals("0671", second.queryParameter("q"))
        assertNull(second.queryParameter("cursor"))
        assertNull(second.queryParameter("blocked"))
        assertNull("a search answers one page", search.nextCursor)
    }

    @Test
    fun clientChangesSendOnlyWhatChangedWithIfMatch() = runTest {
        tokens.token = "1|abc"
        repeat(4) { server.enqueue(json(200, """{"data":$CLIENT}""")) }

        source.updateClient("c1", 7, ClientChanges(phone = "", notes = " Нюд "))
        source.blockClient("c1", "  ")
        source.unblockClient("c1")
        source.mergeClients("c2", "c1")

        val patch = server.takeRequest()
        assertEquals("PATCH", patch.method)
        assertEquals("/api/v1/clients/c1", patch.url.encodedPath)
        assertEquals("7", patch.headers["If-Match"])
        assertEquals("""{"phone":"","notes":"Нюд"}""", patch.body!!.utf8())
        val block = server.takeRequest()
        assertEquals("/api/v1/clients/c1/block", block.url.encodedPath)
        assertEquals("a blank reason is none", "{}", block.body!!.utf8())
        assertEquals("/api/v1/clients/c1/unblock", server.takeRequest().url.encodedPath)
        val merge = server.takeRequest()
        assertEquals("/api/v1/clients/merge", merge.url.encodedPath)
        assertEquals("""{"from_client_id":"c2","into_client_id":"c1"}""", merge.body!!.utf8())
    }

    @Test
    fun theMastersAreReadAndChangedWithIfMatchAndExplicitNulls() = runTest {
        tokens.token = "1|abc"
        val master = """{"id":"s2","display_name":"Ірина","bio":null,"color":"#2a62b8","position":1,"is_bookable":false,"is_active":true,"has_account":false,"version":4}"""
        server.enqueue(json(200, """{"data":[$master]}"""))
        server.enqueue(json(200, """{"data":$master}"""))

        val staff = (source.staff() as ApiResult.Success).value
        source.updateStaff("s2", 4, StaffChanges(displayName = " Ірина К. ", color = Patch(null), bio = Patch("  "), isBookable = true, position = 0))

        assertEquals(listOf(StaffDetails("s2", "Ірина", null, "#2a62b8", 1, isBookable = false, isActive = true, hasAccount = false, version = 4)), staff)
        assertEquals("/api/v1/staff", server.takeRequest().url.encodedPath)
        val patch = server.takeRequest()
        assertEquals("PATCH", patch.method)
        assertEquals("/api/v1/staff/s2", patch.url.encodedPath)
        assertEquals("4", patch.headers[HEADER_IF_MATCH])
        assertEquals("""{"display_name":"Ірина К.","bio":null,"color":null,"position":0,"is_bookable":true}""", patch.body!!.utf8())
    }

    @Test
    fun theTenantModeGoesToPatchTenant() = runTest {
        tokens.token = "1|abc"
        server.enqueue(json(200, """{"data":{"id":"t1","slug":"demo","name":"Демо","mode":"studio","version":5}}"""))

        val profile = (source.updateTenantProfile(4, TenantProfileChanges(mode = TenantMode.Studio)) as ApiResult.Success).value

        val patch = server.takeRequest()
        assertEquals("/api/v1/tenant", patch.url.encodedPath)
        assertEquals("4", patch.headers[HEADER_IF_MATCH])
        assertEquals("""{"mode":"studio"}""", patch.body!!.utf8())
        assertEquals(TenantMode.Studio, profile.mode)
    }

    private class FakeTokens : AuthTokenProvider {
        @Volatile var token: String? = null
        val unauthorized = mutableListOf<String>()

        override fun currentToken(): String? = token

        override fun onUnauthorized(token: String) {
            unauthorized += token
        }
    }

    private companion object {
        const val CLIENT = """{"id":"c1","display_name":"Олена","phone":null,"visits_count":0,"version":8}"""

        const val APPOINTMENT =
            """{"data":{"id":"a1","status":"confirmed","starts_at":"2026-12-08T10:15:00+02:00","ends_at":"2026-12-08T11:15:00+02:00","version":2}}"""
    }
}
