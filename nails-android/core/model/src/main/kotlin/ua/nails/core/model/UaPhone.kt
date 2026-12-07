package ua.nails.core.model

/** Ukrainian phone numbers in E.164 (+380XXXXXXXXX). Server-side validation stays authoritative. */
object UaPhone {
    const val COUNTRY_PREFIX = "+380"
    const val NATIONAL_DIGITS = 9

    /**
     * Accepts what people type or paste: "67 123 45 67", "0671234567", "380671234567",
     * "+38 (067) 123-45-67". Returns "+380671234567" or null when it is not a UA number.
     */
    fun normalize(input: String): String? {
        val digits = input.filter { it.isDigit() }
        val national = when {
            digits.length == NATIONAL_DIGITS -> digits
            digits.length == 10 && digits.startsWith("0") -> digits.substring(1)
            digits.length == 12 && digits.startsWith("380") -> digits.substring(3)
            else -> return null
        }
        if (national.startsWith("0")) return null
        return COUNTRY_PREFIX + national
    }

    /** "+380671234567" → "+380 67 123 45 67"; anything else is returned as is. */
    fun display(e164: String): String {
        if (!e164.startsWith(COUNTRY_PREFIX) || e164.length != COUNTRY_PREFIX.length + NATIONAL_DIGITS) return e164
        val n = e164.substring(COUNTRY_PREFIX.length)
        if (!n.all { it.isDigit() }) return e164
        return "$COUNTRY_PREFIX ${n.substring(0, 2)} ${n.substring(2, 5)} ${n.substring(5, 7)} ${n.substring(7)}"
    }

    /** Keeps only the 9 national digits the user is allowed to type after the fixed "+380" prefix. */
    fun nationalDigits(input: String): String {
        val digits = input.filter { it.isDigit() }
        val national = when {
            digits.length > NATIONAL_DIGITS && digits.startsWith("380") -> digits.substring(3)
            digits.length > NATIONAL_DIGITS && digits.startsWith("0") -> digits.substring(1)
            else -> digits
        }
        return national.take(NATIONAL_DIGITS)
    }
}
