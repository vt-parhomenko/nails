package ua.nails.core.designsystem.theme

import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.TextUnit
import androidx.compose.ui.unit.dp

/**
 * Sizes of the home screen widget (plan 1.4.11). Glance has no `MaterialTheme`: it takes plain Dp and text sizes, so
 * the widget gets them here, like the screens get [Spacing]. Text sizes are the app's type scale ([NailsTypography]),
 * colors come from the same palettes through Glance `ColorProviders` (`nailsColorScheme()`).
 */
object NailsWidgetTokens {
    val padding: Dp = 12.dp
    val gap: Dp = 4.dp
    val rowSpacing: Dp = 6.dp

    /** A mode tab («Сьогодні», «Завтра», «Тиждень»): a rounded label, the selected one filled. */
    val tabPaddingHorizontal: Dp = 10.dp
    val tabPaddingVertical: Dp = 4.dp
    val tabCornerRadius: Dp = 16.dp

    /** The refresh button: a 48 dp touch target around a 24 dp icon. */
    val iconButtonSize: Dp = 48.dp
    val iconSize: Dp = 24.dp

    /** Occupancy bar of a day in the week mode. */
    val occupancyBarHeight: Dp = 6.dp
    val occupancyBarCornerRadius: Dp = 3.dp

    /** Width of the weekday column in the week mode («Пн 7»), so the bars line up. */
    val weekdayWidth: Dp = 52.dp

    /** Below this width the refresh button is left out, so the three tabs still fit (a 3×2 widget on a phone). */
    val compactWidth: Dp = 240.dp

    /**
     * Sizes of SizeMode.Responsive: compact (no refresh button), regular, and wider ones so that the strip of the day
     * takes more columns on a wider widget (the launcher draws the largest size that fits).
     */
    val compactSize: DpSize = DpSize(180.dp, 110.dp)
    val regularSize: DpSize = DpSize(compactWidth, 110.dp)
    val wideSize: DpSize = DpSize(300.dp, 110.dp)
    val widestSize: DpSize = DpSize(400.dp, 110.dp)

    /**
     * The strip of the day (plan 1.4.13): the day grid's tiles in rows of equal cells. The narrowest cell still fits
     * a time like «10:30» on one line (wider with a larger font); a tile has two short lines — the time and an icon,
     * a first name or a length.
     */
    val stripCellMinWidth: Dp = 40.dp
    val stripTileHeight: Dp = 38.dp
    val stripGap: Dp = 4.dp
    val stripTilePadding: Dp = 2.dp
    val stripIconSize: Dp = 14.dp
    val stripCornerRadius: Dp = 8.dp

    /** The outline of a free tile, and the bolder one of a tile open for clients (as in the day grid). */
    val stripBorder: Dp = 1.dp
    val stripBorderStrong: Dp = 2.dp

    val titleText: TextUnit = NailsTypography.titleSmall.fontSize
    val bodyText: TextUnit = NailsTypography.bodyMedium.fontSize
    val captionText: TextUnit = NailsTypography.labelMedium.fontSize
}
