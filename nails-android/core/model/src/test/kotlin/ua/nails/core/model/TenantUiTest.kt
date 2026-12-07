package ua.nails.core.model

import java.time.OffsetDateTime
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class TenantUiTest {
    private val staff = listOf(StaffMember("s1", "Олена"), StaffMember("s2", " "))

    @Test
    fun onlyTheStudioOwnerGetsStudioControls() {
        assertTrue(TenantUi(TenantMode.Studio, MembershipRole.Owner).showsStudioControls)
        assertFalse("a studio master sees the solo interface", TenantUi(TenantMode.Studio, MembershipRole.Master).showsStudioControls)
        assertFalse(TenantUi(TenantMode.Solo, MembershipRole.Owner).showsStudioControls)
        assertFalse(TenantUi.Solo.showsStudioControls)
    }

    @Test
    fun staffNamesIgnoreBlankAndUnknown() {
        val ui = TenantUi(TenantMode.Studio, MembershipRole.Owner, "s1", staff)
        assertEquals("Олена", ui.staffName("s1"))
        assertNull(ui.staffName("s2"))
        assertNull(ui.staffName("nope"))
    }

    @Test
    fun unknownApiValuesGiveTheSmallerInterface() {
        assertEquals(TenantMode.Studio, TenantMode.fromApi("studio"))
        assertEquals(TenantMode.Solo, TenantMode.fromApi("galaxy"))
        assertEquals(MembershipRole.Owner, MembershipRole.fromApi("owner"))
        assertEquals(MembershipRole.Master, MembershipRole.fromApi(null))
    }

    @Test
    fun dayAppointmentsOfAllMastersAreSortedByInstant() {
        fun appointment(id: String, staffId: String, start: String) = CalendarAppointment(
            id = id,
            staffId = staffId,
            status = AppointmentStatus.Confirmed,
            startsAt = OffsetDateTime.parse(start),
            endsAt = OffsetDateTime.parse(start).plusHours(1),
            bufferBeforeMin = 0,
            bufferAfterMin = 0,
            clientName = null,
            serviceNames = emptyList(),
        )
        val day = CalendarDay(
            date = java.time.LocalDate.of(2026, 12, 7),
            staff = listOf(
                StaffDay("s1", emptyList(), emptyList(), listOf(appointment("b", "s1", "2026-12-07T12:00:00+02:00"))),
                // 09:30Z = 11:30 in Kyiv: earlier than 12:00+02:00 although the text sorts later.
                StaffDay("s2", emptyList(), emptyList(), listOf(appointment("a", "s2", "2026-12-07T09:30:00Z"))),
            ),
        )
        assertEquals(listOf("a", "b"), day.appointments.map { it.id })
    }
}
