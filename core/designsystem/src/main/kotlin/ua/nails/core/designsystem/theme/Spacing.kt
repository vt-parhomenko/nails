package ua.nails.core.designsystem.theme

import androidx.compose.runtime.Immutable
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/** Spacing tokens: screens use these instead of literal dp values. */
@Immutable
data class Spacing(
    val extraSmall: Dp = 4.dp,
    val small: Dp = 8.dp,
    val medium: Dp = 16.dp,
    val large: Dp = 24.dp,
    val extraLarge: Dp = 32.dp,
    /** Max width of forms on tablets and in landscape (targetSdk 37 ignores orientation locks). */
    val formMaxWidth: Dp = 480.dp,
    /** Progress indicator inside a button, sized like the button label. */
    val buttonProgressSize: Dp = 20.dp,
    val buttonProgressStroke: Dp = 2.dp,
    /** A week column at least this wide also shows client names, not only times (tablets, landscape). */
    val weekColumnWithNames: Dp = 88.dp,
    /** Room under a list for a floating action button (56 dp + its margin), so it never covers the last row. */
    val fabClearance: Dp = 72.dp,
    /** Minimum height of a week column, so an empty day is still easy to tap. */
    val weekColumnMinHeight: Dp = 160.dp,
    /** Width of a short label in front of form controls («Робота», «Перерва», «З»), so the controls line up. */
    val formLabelWidth: Dp = 72.dp,
    /** A color sample of a color scheme in the settings (plan 1.4.12). */
    val swatchSize: Dp = 24.dp,
    /** Largest side of the QR code on the screen (plan 1.4.10): big enough to scan from a phone, not wider on tablets. */
    val qrMaxSize: Dp = 360.dp,
    /** A photo in a list row: the portfolio, the cover and avatar of the landing (plan 1.4.5). */
    val thumbnailSize: Dp = 72.dp,
    /**
     * The day grid (plan 1.4.13): the narrowest cell — four columns on a 360 dp phone at the normal font size, with a
     * time like «09:45–10:45» still on one line — and the lowest tile, three short lines.
     */
    val gridCellMinWidth: Dp = 76.dp,
    val gridTileMinHeight: Dp = 68.dp,
    /** Gap between tiles of the day grid, across and down. */
    val gridGap: Dp = 4.dp,
    /** A state icon on a tile of the day grid and a color sample of its legend. */
    val gridIconSize: Dp = 16.dp,
    /** The outline of a free tile, and the bolder one of a tile open for clients. */
    val gridBorder: Dp = 1.dp,
    val gridBorderStrong: Dp = 2.dp,
    /**
     * The microphone button (plan 1.6.1): how far the finger slides up to keep recording without holding, and left to
     * cancel it (gestures as in Telegram voice messages).
     */
    val voiceLockDistance: Dp = 72.dp,
    val voiceCancelDistance: Dp = 96.dp,
    /** The sound level bar of a recording. */
    val voiceLevelHeight: Dp = 8.dp,
)

val LocalSpacing = staticCompositionLocalOf { Spacing() }
