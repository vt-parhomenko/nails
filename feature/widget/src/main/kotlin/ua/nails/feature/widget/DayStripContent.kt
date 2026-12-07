package ua.nails.feature.widget

import android.content.Context
import androidx.annotation.DrawableRes
import androidx.compose.material3.ColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.unit.Dp
import androidx.glance.ColorFilter
import androidx.glance.GlanceModifier
import androidx.glance.GlanceTheme
import androidx.glance.Image
import androidx.glance.ImageProvider
import androidx.glance.LocalContext
import androidx.glance.action.Action
import androidx.glance.action.clickable
import androidx.glance.appwidget.action.actionStartActivity
import androidx.glance.appwidget.cornerRadius
import androidx.glance.background
import androidx.glance.color.ColorProvider
import androidx.glance.layout.Alignment
import androidx.glance.layout.Box
import androidx.glance.layout.Column
import androidx.glance.layout.Row
import androidx.glance.layout.Spacer
import androidx.glance.layout.fillMaxSize
import androidx.glance.layout.fillMaxWidth
import androidx.glance.layout.height
import androidx.glance.layout.padding
import androidx.glance.layout.size
import androidx.glance.layout.width
import androidx.glance.semantics.contentDescription
import androidx.glance.semantics.semantics
import androidx.glance.text.FontWeight
import androidx.glance.text.Text
import androidx.glance.text.TextAlign
import androidx.glance.text.TextStyle
import androidx.glance.unit.ColorProvider
import java.time.Duration
import java.time.LocalDate
import java.time.ZoneId
import ua.nails.core.designsystem.R as DesignR
import ua.nails.core.designsystem.theme.NailsWidgetTokens
import ua.nails.core.designsystem.theme.nailsColorScheme
import ua.nails.core.model.Appearance
import ua.nails.core.model.GridSegment
import ua.nails.core.model.GridTile
import ua.nails.core.model.SeatState
import ua.nails.core.model.ThemeMode
import ua.nails.core.ui.R as UiR
import ua.nails.core.ui.appointment.fullLabelRes
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.grid.TileLook
import ua.nails.core.ui.grid.colors
import ua.nails.core.ui.grid.look
import ua.nails.core.ui.grid.stateLabel

/**
 * Colors of the day grid's tiles ([TileLook.colors], the same roles as the day screen) for Glance: «Як у системі»
 * gives the light and the dark palette and the launcher picks one; «Світла» / «Темна» put the same palette in both.
 */
internal class TilePalette(private val light: ColorScheme, private val dark: ColorScheme) {
    fun of(look: TileLook): TileProviders {
        val day = look.colors(light)
        val night = look.colors(dark)
        return TileProviders(
            container = ColorProvider(day.container, night.container),
            content = ColorProvider(day.content, night.content),
            border = day.border?.let { ColorProvider(it, night.border ?: it) },
            strongBorder = day.strongBorder,
        )
    }
}

internal data class TileProviders(
    val container: ColorProvider,
    val content: ColorProvider,
    val border: ColorProvider?,
    val strongBorder: Boolean,
)

internal fun tilePalette(appearance: Appearance): TilePalette {
    val light = nailsColorScheme(appearance.colorScheme, dark = false)
    val dark = nailsColorScheme(appearance.colorScheme, dark = true)
    return when (appearance.themeMode) {
        ThemeMode.System -> TilePalette(light, dark)
        ThemeMode.Light -> TilePalette(light, light)
        ThemeMode.Dark -> TilePalette(dark, dark)
    }
}

/**
 * How the strip of the day is laid out at the widget's width: as many cells as fit at least
 * [NailsWidgetTokens.stripCellMinWidth] wide (wider with a larger font), 3–[MAX_STRIP_COLUMNS]; the cells share the
 * width, so the rows line up.
 */
internal data class StripLayout(val columns: Int, val cell: Dp) {
    fun width(cells: Int): Dp = cell * cells + NailsWidgetTokens.stripGap * (cells - 1)

    companion object {
        fun of(widgetWidth: Dp, fontScale: Float): StripLayout {
            val gap = NailsWidgetTokens.stripGap
            val width = widgetWidth - NailsWidgetTokens.padding * 2
            val minCell = NailsWidgetTokens.stripCellMinWidth * fontScale.coerceAtLeast(1f)
            val columns = ((width + gap) / (minCell + gap)).toInt().coerceIn(MIN_STRIP_COLUMNS, MAX_STRIP_COLUMNS)
            return StripLayout(columns, (width - gap * (columns - 1)) / columns)
        }
    }
}

/** The master's name above a strip when the widget shows several masters. */
@Composable
internal fun StripMasterName(strip: DayStrip) {
    val context = LocalContext.current
    Text(
        text = strip.masterName ?: context.getString(R.string.widget_master_unnamed),
        style = TextStyle(color = GlanceTheme.colors.onSurface, fontSize = NailsWidgetTokens.captionText, fontWeight = FontWeight.Medium),
        maxLines = 1,
        modifier = GlanceModifier.padding(vertical = NailsWidgetTokens.gap),
    )
}

/**
 * One row of the strip: tiles of the day grid on exact cells. Every tile carries its trailing gap, so a row has at
 * most [MAX_STRIP_COLUMNS] children (Glance allows ten).
 */
@Composable
internal fun StripRow(
    row: List<GridSegment>,
    strip: DayStrip,
    layout: StripLayout,
    date: LocalDate,
    zone: ZoneId,
    palette: TilePalette,
    links: ScheduleWidgetLinks,
) {
    val context = LocalContext.current
    Row(modifier = GlanceModifier.fillMaxWidth().padding(bottom = NailsWidgetTokens.stripGap)) {
        row.forEach { segment ->
            StripTile(segment, layout.width(segment.cells), zone, palette, segment.tile.action(context, date, zone, strip.staffId, links))
        }
    }
}

/** Where a tap leads, as in the day grid: an appointment, a new appointment at a free seat, otherwise the day. */
private fun GridTile.action(context: Context, date: LocalDate, zone: ZoneId, staffId: String, links: ScheduleWidgetLinks): Action {
    val free = this is GridTile.Seat && state != SeatState.Past || this is GridTile.Gap && !past
    return when {
        this is GridTile.Booked -> actionStartActivity(links.appointment(context, appointment.id))
        free -> actionStartActivity(links.book(context, date, start.atZoneSameInstant(zone).toLocalTime(), staffId))
        else -> actionStartActivity(links.day(context, date))
    }
}

@Composable
private fun StripTile(segment: GridSegment, width: Dp, zone: ZoneId, palette: TilePalette, onClick: Action) {
    val context = LocalContext.current
    val tile = segment.tile
    val colors = palette.of(tile.look())
    val border = colors.border
    val borderWidth = if (colors.strongBorder) NailsWidgetTokens.stripBorderStrong else NailsWidgetTokens.stripBorder
    // Glance has no border: an outlined tile is the outline's color with the tile's color inside it.
    val outer = GlanceModifier
        .fillMaxSize()
        .cornerRadius(NailsWidgetTokens.stripCornerRadius)
        .background(border ?: colors.container)
        .semantics { contentDescription = tile.description(context, zone) }
        .clickable(onClick)
    Box(
        modifier = GlanceModifier
            .width(width + NailsWidgetTokens.stripGap)
            .height(NailsWidgetTokens.stripTileHeight)
            .padding(end = NailsWidgetTokens.stripGap),
    ) {
        Box(modifier = if (border != null) outer.padding(borderWidth) else outer) {
            Box(
                modifier = GlanceModifier
                    .fillMaxSize()
                    .cornerRadius(NailsWidgetTokens.stripCornerRadius - borderWidth)
                    .background(colors.container)
                    .padding(NailsWidgetTokens.stripTilePadding),
                contentAlignment = Alignment.Center,
            ) {
                TileLines(tile, segment.cells, zone, colors)
            }
        }
    }
}

/** Two short lines: the time, then an icon (seats, a break), a name (an appointment), a length or a dash. */
@Composable
private fun TileLines(tile: GridTile, cells: Int, zone: ZoneId, colors: TileProviders) {
    val context = LocalContext.current
    val bold = tile is GridTile.Seat && tile.state == SeatState.Open || tile is GridTile.Booked
    val time = when (tile) {
        is GridTile.Booked -> UkFormats.time(tile.appointment.startsAt, zone)
        else -> UkFormats.time(tile.start, zone)
    }
    Column(horizontalAlignment = Alignment.CenterHorizontally, modifier = GlanceModifier.fillMaxWidth()) {
        LineText(time, colors.content, if (bold) FontWeight.Bold else FontWeight.Medium)
        when (tile) {
            is GridTile.Seat -> when (tile.state) {
                SeatState.Open -> LineIcon(DesignR.drawable.nails_ic_check_circle, colors.content)
                SeatState.NotOpen -> LineIcon(DesignR.drawable.nails_ic_lock, colors.content)
                SeatState.Unknown -> LineIcon(DesignR.drawable.nails_ic_add, colors.content)
                SeatState.Past -> LineText(context.getString(UiR.string.grid_seat_past), colors.content)
            }
            is GridTile.Gap -> LineText(minutesText(context, Duration.between(tile.start, tile.end).toMinutes().toInt()), colors.content)
            is GridTile.Booked -> {
                val name = tile.appointment.clientName?.takeIf { it.isNotBlank() } ?: context.getString(R.string.widget_client_unknown)
                // One cell: the first name, as the master calls the client; the full one for TalkBack.
                LineText(if (cells > 1) name else name.substringBefore(' '), colors.content)
            }
            is GridTile.Break -> LineIcon(DesignR.drawable.nails_ic_break, colors.content)
            is GridTile.Off -> LineText(context.getString(R.string.widget_strip_off), colors.content)
        }
    }
}

@Composable
private fun LineText(text: String, color: ColorProvider, weight: FontWeight = FontWeight.Normal) {
    Text(
        text = text,
        style = TextStyle(color = color, fontSize = NailsWidgetTokens.captionText, fontWeight = weight, textAlign = TextAlign.Center),
        maxLines = 1,
        modifier = GlanceModifier.fillMaxWidth(),
    )
}

@Composable
private fun LineIcon(@DrawableRes icon: Int, color: ColorProvider) {
    Image(
        provider = ImageProvider(icon),
        contentDescription = null,
        modifier = GlanceModifier.size(NailsWidgetTokens.stripIconSize),
        colorFilter = ColorFilter.tint(color),
    )
}

/** Under the strips: how many seats clients can book now, or that the widget does not know it (stale or offline). */
@Composable
internal fun StripStates(openForClients: Int?) {
    val context = LocalContext.current
    val caption = TextStyle(color = GlanceTheme.colors.onSurfaceVariant, fontSize = NailsWidgetTokens.captionText)
    Row(
        modifier = GlanceModifier.fillMaxWidth().padding(bottom = NailsWidgetTokens.gap),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        if (openForClients != null && openForClients > 0) {
            Image(
                provider = ImageProvider(DesignR.drawable.nails_ic_check_circle),
                contentDescription = null,
                modifier = GlanceModifier.size(NailsWidgetTokens.stripIconSize),
                colorFilter = ColorFilter.tint(GlanceTheme.colors.primary),
            )
            Spacer(GlanceModifier.width(NailsWidgetTokens.gap))
        }
        Text(
            text = when {
                openForClients == null -> context.getString(R.string.widget_strip_states_unknown)
                openForClients == 0 -> context.getString(R.string.widget_strip_open_none)
                else -> context.getString(R.string.widget_strip_open_count, openForClients)
            },
            style = caption,
            maxLines = 2,
        )
    }
}

/** What TalkBack says about a tile: its time and its state, an appointment also the client and the services. */
private fun GridTile.description(context: Context, zone: ZoneId): String {
    val range = "${UkFormats.time(start, zone)}–${UkFormats.time(end, zone)}"
    return when (this) {
        is GridTile.Seat -> listOf(UkFormats.time(start, zone), context.getString(stateLabel()))
        is GridTile.Booked -> listOfNotNull(
            "${UkFormats.time(appointment.startsAt, zone)}–${UkFormats.time(appointment.endsAt, zone)}",
            appointment.clientName?.takeIf { it.isNotBlank() } ?: context.getString(R.string.widget_client_unknown),
            appointment.serviceNames.joinToString(", ").takeIf { it.isNotEmpty() },
            context.getString(appointment.status.fullLabelRes()),
        )
        else -> listOf(range, context.getString(stateLabel()))
    }.joinToString(", ")
}

/** "15 хв", "1 год 30 хв" without Compose resources: Glance has its own context. */
private fun minutesText(context: Context, minutes: Int): String {
    val hours = minutes / MINUTES_IN_HOUR
    val rest = minutes % MINUTES_IN_HOUR
    return when {
        hours == 0 -> context.getString(UiR.string.duration_minutes, rest)
        rest == 0 -> context.getString(UiR.string.duration_hours, hours)
        else -> context.getString(UiR.string.duration_hours_minutes, hours, rest)
    }
}

private const val MINUTES_IN_HOUR = 60
private const val MIN_STRIP_COLUMNS = 3

/** Glance draws at most ten children in a row. */
internal const val MAX_STRIP_COLUMNS = 10
