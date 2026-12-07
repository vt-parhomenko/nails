package ua.nails.core.model

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class UaPhoneTest {
    @Test
    fun normalizesCommonInputs() {
        listOf(
            "671234567",
            "067 123 45 67",
            "0671234567",
            "380671234567",
            "+380671234567",
            "+38 (067) 123-45-67",
        ).forEach { assertEquals(it, "+380671234567", UaPhone.normalize(it)) }
    }

    @Test
    fun rejectsWrongLengthOrForeignNumbers() {
        listOf("", "12345", "06712345678", "+48671234567", "000000000", "+3800671234567").forEach {
            assertNull(it, UaPhone.normalize(it))
        }
    }

    @Test
    fun nationalDigitsStripsPastedPrefixAndLimitsLength() {
        assertEquals("671234567", UaPhone.nationalDigits("+380 67 123 45 67"))
        assertEquals("671234567", UaPhone.nationalDigits("0671234567"))
        assertEquals("67123", UaPhone.nationalDigits("67-123"))
        assertEquals("671234567", UaPhone.nationalDigits("6712345678999"))
    }

    @Test
    fun displayGroupsDigitsOfUaNumbersOnly() {
        assertEquals("+380 67 123 45 67", UaPhone.display("+380671234567"))
        assertEquals("+48123456789", UaPhone.display("+48123456789"))
        assertEquals("+38067123456", UaPhone.display("+38067123456"))
    }

    @Test
    fun statusFromApiFallsBackToUnknown() {
        assertEquals(AppointmentStatus.NoShow, AppointmentStatus.fromApi("no_show"))
        assertEquals(AppointmentStatus.Unknown, AppointmentStatus.fromApi("something_new"))
        assertEquals(AppointmentStatus.Unknown, AppointmentStatus.fromApi(null))
        assertEquals(AppointmentStatus.Unknown, AppointmentStatus.fromApi(""))
    }
}
