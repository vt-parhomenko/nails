package ua.nails.core.ui.format

import java.math.BigDecimal

/**
 * "650", "650,50", "1 250.5" → kopiyky; null for anything else, a negative amount, more than two decimals or more
 * than the server allows (1 000 000 ₴, architecture 7.16, 7.19).
 */
fun parseHryvnias(input: String): Long? {
    val normalized = input.filterNot { it.isWhitespace() || it == ' ' || it == ' ' }.replace(',', '.')
    if (normalized.isEmpty() || !AMOUNT.matches(normalized)) return null
    val kopiyky = BigDecimal(normalized).movePointRight(2).longValueExact()
    return kopiyky.takeIf { it in 0..MAX_AMOUNT_MINOR }
}

/** Kopiyky as the master types them back: "650", "650,50" (no group separators, so the field parses it again). */
fun editableHryvnias(amountMinor: Long): String =
    if (amountMinor % KOPIYKY == 0L) (amountMinor / KOPIYKY).toString() else "%d,%02d".format(amountMinor / KOPIYKY, amountMinor % KOPIYKY)

private val AMOUNT = Regex("""\d{1,9}(\.\d{1,2})?""")
private const val MAX_AMOUNT_MINOR = 100_000_000L
private const val KOPIYKY = 100L
