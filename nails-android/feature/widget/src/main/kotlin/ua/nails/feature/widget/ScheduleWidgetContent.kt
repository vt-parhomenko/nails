package ua.nails.feature.widget

import android.os.Build
import androidx.annotation.StringRes
import androidx.compose.runtime.Composable
import androidx.glance.ColorFilter
import androidx.glance.GlanceModifier
import androidx.glance.GlanceTheme
import androidx.glance.Image
import androidx.glance.ImageProvider
import androidx.glance.LocalContext
import androidx.glance.LocalSize
import androidx.glance.action.Action
import androidx.glance.action.actionParametersOf
import androidx.glance.action.clickable
import androidx.glance.appwidget.LinearProgressIndicator
import androidx.glance.appwidget.action.actionRunCallback
import androidx.glance.appwidget.action.actionStartActivity
import androidx.glance.appwidget.appWidgetBackground
import androidx.glance.appwidget.components.FilledButton
import androidx.glance.appwidget.cornerRadius
import androidx.glance.appwidget.lazy.LazyColumn
import androidx.glance.appwidget.lazy.items
import androidx.glance.background
import androidx.glance.color.ColorProviders
import androidx.glance.layout.Alignment
import androidx.glance.layout.Box
import androidx.glance.layout.Column
import androidx.glance.layout.ColumnScope
import androidx.glance.layout.Row
import androidx.glance.layout.Spacer
import androidx.glance.layout.fillMaxSize
import androidx.glance.layout.fillMaxWidth
import androidx.glance.layout.height
import androidx.glance.layout.padding
import androidx.glance.layout.size
import androidx.glance.layout.width
import androidx.glance.material3.ColorProviders as material3ColorProviders
import androidx.glance.text.FontWeight
import androidx.glance.text.Text
import androidx.glance.text.TextStyle
import androidx.glance.unit.ColorProvider
import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import ua.nails.core.designsystem.R as DesignR
import ua.nails.core.designsystem.theme.NailsWidgetTokens
import ua.nails.core.designsystem.theme.nailsColorScheme
import ua.nails.core.model.Appearance
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.ThemeMode
import ua.nails.core.ui.appointment.labelRes
import ua.nails.core.ui.format.UkFormats

/**
 * Glance colors of the chosen scheme and mode (plan 1.4.12): «Як у системі» gives the light and the dark palette and
 * the launcher picks one; «Світла» / «Темна» put the same palette in both.
 */
internal fun widgetColors(appearance: Appearance): ColorProviders {
    val light = nailsColorScheme(appearance.colorScheme, dark = false)
    val dark = nailsColorScheme(appearance.colorScheme, dark = true)
    return when (appearance.themeMode) {
        ThemeMode.System -> material3ColorProviders(light = light, dark = dark)
        ThemeMode.Light -> material3ColorProviders(light = light, dark = light)
        ThemeMode.Dark -> material3ColorProviders(light = dark, dark = dark)
    }
}

/** The whole widget for [state]; tests find rows by text and click actions (Glance has no test tags). */
@Composable
internal fun ScheduleWidgetContent(
    state: ScheduleWidgetState,
    links: ScheduleWidgetLinks,
    palette: TilePalette = tilePalette(Appearance()),
) {
    Column(
        modifier = GlanceModifier
            .fillMaxSize()
            // `surface`, not Glance's widgetBackground: the palette tests check text contrast on the app's surfaces.
            .background(GlanceTheme.colors.surface)
            .appWidgetBackground()
            .widgetCornerRadius()
            .padding(NailsWidgetTokens.padding),
    ) {
        when (state) {
            ScheduleWidgetState.SignedOut -> SignedOut(links)
            is ScheduleWidgetState.Day -> {
                Header(state.mode)
                DayContent(state, links, palette)
            }
            is ScheduleWidgetState.Week -> {
                Header(ScheduleWidgetMode.Week)
                WeekContent(state, links)
            }
        }
    }
}

/** Without a sign-in the widget shows no data at all (ТЗ): only the way into the app. */
@Composable
private fun SignedOut(links: ScheduleWidgetLinks) {
    val context = LocalContext.current
    Column(
        modifier = GlanceModifier.fillMaxSize(),
        verticalAlignment = Alignment.CenterVertically,
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        Text(text = context.getString(R.string.widget_title), style = titleStyle(), maxLines = 1)
        Spacer(GlanceModifier.height(NailsWidgetTokens.gap))
        Text(text = context.getString(R.string.widget_signed_out_hint), style = captionStyle(), maxLines = 2)
        Spacer(GlanceModifier.height(NailsWidgetTokens.rowSpacing))
        FilledButton(
            text = context.getString(R.string.widget_sign_in),
            onClick = actionStartActivity(links.app(context)),
        )
    }
}

/** Mode tabs and, when there is room, the refresh button. */
@Composable
private fun Header(selected: ScheduleWidgetMode) {
    val context = LocalContext.current
    Row(modifier = GlanceModifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
        ScheduleWidgetMode.entries.forEach { mode ->
            ModeTab(context.getString(mode.labelRes()), selected = mode == selected, mode = mode)
            Spacer(GlanceModifier.width(NailsWidgetTokens.gap))
        }
        Spacer(GlanceModifier.defaultWeight())
        if (LocalSize.current.width >= NailsWidgetTokens.compactWidth) {
            Box(
                modifier = GlanceModifier
                    .size(NailsWidgetTokens.iconButtonSize)
                    .clickable(actionRunCallback<RefreshScheduleWidget>()),
                contentAlignment = Alignment.Center,
            ) {
                Image(
                    provider = ImageProvider(DesignR.drawable.nails_ic_refresh),
                    contentDescription = context.getString(R.string.widget_refresh),
                    modifier = GlanceModifier.size(NailsWidgetTokens.iconSize),
                    colorFilter = ColorFilter.tint(GlanceTheme.colors.onSurfaceVariant),
                )
            }
        }
    }
}

@Composable
private fun ModeTab(label: String, selected: Boolean, mode: ScheduleWidgetMode) {
    val tab = GlanceModifier
        .cornerRadius(NailsWidgetTokens.tabCornerRadius)
        .clickable(actionRunCallback<SelectScheduleWidgetMode>(actionParametersOf(MODE_PARAMETER to mode.key)))
    Box(
        modifier = (if (selected) tab.background(GlanceTheme.colors.secondaryContainer) else tab)
            .padding(horizontal = NailsWidgetTokens.tabPaddingHorizontal, vertical = NailsWidgetTokens.tabPaddingVertical),
    ) {
        Text(
            text = label,
            style = TextStyle(
                color = if (selected) GlanceTheme.colors.onSecondaryContainer else GlanceTheme.colors.onSurfaceVariant,
                fontSize = NailsWidgetTokens.captionText,
                fontWeight = if (selected) FontWeight.Bold else FontWeight.Medium,
            ),
            maxLines = 1,
        )
    }
}

@Composable
private fun ColumnScope.DayContent(state: ScheduleWidgetState.Day, links: ScheduleWidgetLinks, palette: TilePalette) {
    val context = LocalContext.current
    val layout = StripLayout.of(LocalSize.current.width, context.resources.configuration.fontScale)
    val openDay = actionStartActivity(links.day(context, state.date))
    Spacer(GlanceModifier.height(NailsWidgetTokens.gap))
    Text(
        text = UkFormats.weekdayDayMonth(state.date, state.today),
        style = titleStyle(),
        maxLines = 1,
        modifier = GlanceModifier.fillMaxWidth().clickable(openDay),
    )
    Spacer(GlanceModifier.height(NailsWidgetTokens.gap))
    val message = when {
        !state.loaded -> R.string.widget_not_loaded
        state.rows.isEmpty() && state.strips.isEmpty() && state.dayOff -> R.string.widget_day_off
        state.rows.isEmpty() && state.strips.isEmpty() -> R.string.widget_day_empty
        else -> null
    }
    Box(modifier = GlanceModifier.fillMaxWidth().defaultWeight()) {
        if (message != null) {
            Text(
                text = context.getString(message),
                style = bodyStyle(GlanceTheme.colors.onSurfaceVariant),
                modifier = GlanceModifier.fillMaxWidth().clickable(openDay),
            )
        } else {
            LazyColumn(modifier = GlanceModifier.fillMaxSize()) {
                // The strip of the day first (plan 1.4.13): the day screen's grid in small tiles, then the list.
                state.strips.forEach { strip ->
                    if (state.strips.size > 1) item { StripMasterName(strip) }
                    items(strip.grid.rows(layout.columns)) { row -> StripRow(row, strip, layout, state.date, state.zone, palette, links) }
                }
                if (state.strips.isNotEmpty()) item { StripStates(state.openForClients) }
                items(state.rows) { row ->
                    when (row) {
                        is DayRow.Booked -> BookedRow(row, state.zone, actionStartActivity(links.appointment(context, row.appointmentId)))
                        is DayRow.Free -> FreeRow(row, state.zone, openDay)
                    }
                }
            }
        }
    }
    UpdatedAt(state.updatedAt, state.today, state.zone)
}

@Composable
private fun BookedRow(row: DayRow.Booked, zone: ZoneId, onClick: Action) {
    val context = LocalContext.current
    val main = if (row.past) GlanceTheme.colors.onSurfaceVariant else GlanceTheme.colors.onSurface
    val details = buildList {
        row.masterName?.let(::add)
        if (row.services.isNotEmpty()) add(row.services.joinToString(", "))
        row.status.labelRes()?.let { add(context.getString(it)) }
    }
    Column(modifier = GlanceModifier.fillMaxWidth().padding(vertical = NailsWidgetTokens.gap).clickable(onClick)) {
        Row(modifier = GlanceModifier.fillMaxWidth()) {
            Text(text = timeRange(row.start, row.end, zone), style = bodyStyle(main, FontWeight.Medium), maxLines = 1)
            Spacer(GlanceModifier.width(NailsWidgetTokens.rowSpacing))
            Text(
                text = row.clientName?.takeIf { it.isNotBlank() } ?: context.getString(R.string.widget_client_unknown),
                style = bodyStyle(main),
                maxLines = 1,
                modifier = GlanceModifier.defaultWeight(),
            )
        }
        if (details.isNotEmpty()) {
            Text(
                text = details.joinToString(" · "),
                style = captionStyle(if (row.status == AppointmentStatus.Pending && !row.past) GlanceTheme.colors.tertiary else null),
                maxLines = 1,
            )
        }
    }
}

@Composable
private fun FreeRow(row: DayRow.Free, zone: ZoneId, onClick: Action) {
    val context = LocalContext.current
    Row(modifier = GlanceModifier.fillMaxWidth().padding(vertical = NailsWidgetTokens.gap).clickable(onClick)) {
        Text(text = timeRange(row.start, row.end, zone), style = bodyStyle(GlanceTheme.colors.primary, FontWeight.Medium), maxLines = 1)
        Spacer(GlanceModifier.width(NailsWidgetTokens.rowSpacing))
        Text(text = context.getString(R.string.widget_free), style = bodyStyle(GlanceTheme.colors.primary), maxLines = 1)
    }
}

@Composable
private fun ColumnScope.WeekContent(state: ScheduleWidgetState.Week, links: ScheduleWidgetLinks) {
    val context = LocalContext.current
    Spacer(GlanceModifier.height(NailsWidgetTokens.gap))
    Text(
        text = UkFormats.dateRange(state.days.first().date, state.days.last().date, state.today),
        style = titleStyle(),
        maxLines = 1,
        modifier = GlanceModifier.fillMaxWidth().clickable(actionStartActivity(links.week(context, state.today))),
    )
    Spacer(GlanceModifier.height(NailsWidgetTokens.gap))
    Box(modifier = GlanceModifier.fillMaxWidth().defaultWeight()) {
        LazyColumn(modifier = GlanceModifier.fillMaxSize()) {
            items(state.days, itemId = { it.date.toEpochDay() }) { day ->
                WeekDayRow(day, actionStartActivity(links.day(context, day.date)))
            }
        }
    }
    UpdatedAt(state.updatedAt, state.today, state.zone)
}

@Composable
private fun WeekDayRow(day: WeekDay, onClick: Action) {
    val context = LocalContext.current
    val summary = when {
        !day.loaded -> context.getString(R.string.widget_week_not_loaded)
        day.dayOff && day.appointments == 0 -> context.getString(R.string.widget_day_off)
        else -> context.resources.getQuantityString(R.plurals.widget_week_appointments, day.appointments, day.appointments)
    }
    Row(
        modifier = GlanceModifier.fillMaxWidth().padding(vertical = NailsWidgetTokens.gap).clickable(onClick),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Text(
            text = "${UkFormats.weekdayShort(day.date)} ${day.date.dayOfMonth}",
            style = bodyStyle(GlanceTheme.colors.onSurface, FontWeight.Medium),
            maxLines = 1,
            modifier = GlanceModifier.width(NailsWidgetTokens.weekdayWidth),
        )
        Column(modifier = GlanceModifier.defaultWeight()) {
            Row(modifier = GlanceModifier.fillMaxWidth()) {
                Text(text = summary, style = captionStyle(), maxLines = 1, modifier = GlanceModifier.defaultWeight())
                day.occupancy?.let { share ->
                    Text(
                        text = context.getString(R.string.widget_week_occupancy, Math.round(share * PERCENT)),
                        style = captionStyle(),
                        maxLines = 1,
                    )
                }
            }
            day.occupancy?.let { share ->
                LinearProgressIndicator(
                    progress = share,
                    modifier = GlanceModifier
                        .fillMaxWidth()
                        .height(NailsWidgetTokens.occupancyBarHeight)
                        .cornerRadius(NailsWidgetTokens.occupancyBarCornerRadius),
                    color = GlanceTheme.colors.primary,
                    backgroundColor = GlanceTheme.colors.surfaceVariant,
                )
            }
        }
    }
}

/** "Оновлено о 14:32", or with the date when it was not today; "not loaded yet" has its own text above. */
@Composable
private fun UpdatedAt(at: Instant?, today: LocalDate, zone: ZoneId) {
    at ?: return
    val context = LocalContext.current
    val moment = at.atZone(zone)
    val time = UkFormats.time(moment)
    val text = if (moment.toLocalDate() == today) {
        context.getString(R.string.widget_updated_at_time, time)
    } else {
        context.getString(R.string.widget_updated_at_date, UkFormats.dayMonth(moment.toLocalDate(), today), time)
    }
    Spacer(GlanceModifier.height(NailsWidgetTokens.gap))
    Text(text = text, style = captionStyle(), maxLines = 1)
}

@StringRes
private fun ScheduleWidgetMode.labelRes(): Int = when (this) {
    ScheduleWidgetMode.Today -> R.string.widget_mode_today
    ScheduleWidgetMode.Tomorrow -> R.string.widget_mode_tomorrow
    ScheduleWidgetMode.Week -> R.string.widget_mode_week
}

private fun timeRange(start: OffsetDateTime, end: OffsetDateTime, zone: ZoneId): String =
    "${UkFormats.time(start, zone)}–${UkFormats.time(end, zone)}"

@Composable
private fun titleStyle() = TextStyle(
    color = GlanceTheme.colors.onSurface,
    fontSize = NailsWidgetTokens.titleText,
    fontWeight = FontWeight.Medium,
)

@Composable
private fun bodyStyle(color: ColorProvider, weight: FontWeight = FontWeight.Normal) =
    TextStyle(color = color, fontSize = NailsWidgetTokens.bodyText, fontWeight = weight)

@Composable
private fun captionStyle(color: ColorProvider? = null) =
    TextStyle(color = color ?: GlanceTheme.colors.onSurfaceVariant, fontSize = NailsWidgetTokens.captionText)

/** The rounded corners of the launcher on Android 12+ (as Glance's Scaffold does); square before. */
private fun GlanceModifier.widgetCornerRadius(): GlanceModifier =
    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) cornerRadius(android.R.dimen.system_app_widget_background_radius) else this

private const val PERCENT = 100
