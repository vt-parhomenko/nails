package ua.nails.core.ui.format

import androidx.compose.runtime.Composable
import androidx.compose.ui.res.stringResource
import ua.nails.core.model.Money
import ua.nails.core.ui.R

/** "650 ₴" (hryvnia, architecture 7.1), "650 EUR" for another currency. */
@Composable
fun Money.text(): String = if (currency == UAH) {
    stringResource(R.string.money_uah, UkFormats.amount(this))
} else {
    stringResource(R.string.money_other, UkFormats.amount(this), currency)
}

/** "від 650 ₴" when the final price depends on the work. */
@Composable
fun Money.text(isFrom: Boolean): String = if (isFrom) stringResource(R.string.money_from, text()) else text()

/** "45 хв", "2 год", "1 год 30 хв". */
@Composable
fun durationText(minutes: Int): String {
    val hours = minutes / MINUTES_IN_HOUR
    val rest = minutes % MINUTES_IN_HOUR
    return when {
        hours == 0 -> stringResource(R.string.duration_minutes, rest)
        rest == 0 -> stringResource(R.string.duration_hours, hours)
        else -> stringResource(R.string.duration_hours_minutes, hours, rest)
    }
}

private const val UAH = "UAH"
private const val MINUTES_IN_HOUR = 60
