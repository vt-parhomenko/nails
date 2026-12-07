package ua.nails.feature.schedule

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.CheckCircle
import androidx.compose.material.icons.filled.Lock
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedCard
import androidx.compose.material3.PlainTooltip
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TooltipAnchorPosition
import androidx.compose.material3.TooltipBox
import androidx.compose.material3.TooltipDefaults
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.material3.rememberTooltipState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Dp
import java.time.Duration
import java.time.OffsetDateTime
import java.time.ZoneId
import kotlin.math.roundToInt
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.icon.NailsIcons
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AppointmentStatus
import ua.nails.core.model.GridSegment
import ua.nails.core.model.GridTile
import ua.nails.core.model.OnlineBooking
import ua.nails.core.model.Phase
import ua.nails.core.model.SeatState
import ua.nails.core.model.Service
import ua.nails.core.model.TenantUi
import ua.nails.core.model.TimeSpan
import ua.nails.core.ui.R as UiR
import ua.nails.core.ui.appointment.labelRes
import ua.nails.core.ui.error.text
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.grid.TileColors
import ua.nails.core.ui.grid.TileLook
import ua.nails.core.ui.grid.colors
import ua.nails.core.ui.grid.look
import ua.nails.core.ui.grid.shortLabel
import ua.nails.core.ui.grid.stateLabel
import ua.nails.core.ui.format.durationText
import ua.nails.core.ui.tenant.LocalTenantUi

/** Where the day grid leads (plan 1.4.13). */
data class SlotGridActions(
    /** A booked tile: the appointment's details. */
    val onAppointment: (String) -> Unit = {},
    /** A free seat or a short window: a new appointment at its start for its master (online only). */
    val onBook: (OffsetDateTime, String) -> Unit = { _, _ -> },
    /** A break or time off: the working schedule. */
    val onOpenSchedule: () -> Unit = {},
    /** Another reference service for "open for clients"; null — each master's shortest online one. */
    val onSelectService: (String?) -> Unit = {},
    /**
     * Whether the grid runs on under the «Новий запис» button (true) or ends above it: the button folds to its icon
     * so it hides less of the last row.
     */
    val onContentUnderButton: (Boolean) -> Unit = {},
)

/**
 * One day of the pager as the slot grid, "like tickets in a cinema" (plan 1.4.13, architecture 10.23): the summary of
 * the day, for which service "open for clients" is computed, the legend of the states shown, then the tiles of every
 * shown master in rows. Pull-to-refresh reloads the calendar and the slots.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun SlotGridPage(
    day: DayUiState,
    zone: ZoneId,
    onRefresh: () -> Unit,
    modifier: Modifier = Modifier,
    canEdit: Boolean = true,
    services: List<Service> = emptyList(),
    actions: SlotGridActions = SlotGridActions(),
) {
    PullToRefreshBox(
        isRefreshing = day.isRefreshing,
        onRefresh = onRefresh,
        modifier = modifier
            .fillMaxSize()
            .testTag(TAG_GRID),
    ) {
        val content = day.content
        val grid = day.grid
        when {
            content is DayContent.Failed -> ScrollableCenter {
                StateMessage(text = content.error.text(), actionLabel = stringResource(R.string.today_retry), onAction = onRefresh)
            }
            content !is DayContent.Loaded || grid == null -> ScrollableCenter { CircularProgressIndicator() }
            else -> GridContent(grid, zone, canEdit, services, actions)
        }
    }
}

@Composable
private fun GridContent(grid: DayGrid, zone: ZoneId, canEdit: Boolean, services: List<Service>, actions: SlotGridActions) {
    val spacing = NailsTheme.spacing
    val tenantUi = LocalTenantUi.current
    val fontScale = LocalDensity.current.fontScale
    val listState = rememberLazyListState()
    val onContentUnderButton by rememberUpdatedState(actions.onContentUnderButton)
    // The bottom padding is exactly the button's place: when it is not all on screen, tiles are under the button.
    LaunchedEffect(listState) { snapshotFlow { listState.canScrollForward }.collect { onContentUnderButton(it) } }
    BoxWithConstraints(Modifier.fillMaxSize()) {
        val columns = gridColumns(maxWidth - spacing.medium * 2, spacing.gridCellMinWidth * fontScale.coerceAtLeast(1f), spacing.gridGap)
        LazyColumn(
            state = listState,
            modifier = Modifier
                .fillMaxSize()
                .testTag(TAG_GRID_LIST),
            // The last rows stay reachable above the "Новий запис" button. Tight above the tiles: on a 360 × 640 phone
            // the busy day's three rows end above the button (SlotGridFitTest).
            contentPadding = PaddingValues(
                start = spacing.medium,
                top = spacing.extraSmall,
                end = spacing.medium,
                bottom = spacing.fabClearance,
            ),
            verticalArrangement = Arrangement.spacedBy(spacing.extraSmall),
        ) {
            item(key = "summary") { GridSummary(grid, zone, tenantUi) }
            item(key = "states") { GridStates(grid, tenantUi, services, canEdit, actions.onSelectService) }
            if (grid.isEmpty) {
                item(key = "empty") {
                    StateMessage(
                        text = stringResource(R.string.grid_day_off),
                        actionLabel = stringResource(R.string.grid_open_schedule),
                        onAction = actions.onOpenSchedule,
                    )
                }
            } else {
                item(key = "legend") { GridLegend(grid.masters.flatMap { master -> master.grid.tiles.map { it.look() } }.toSet()) }
            }
            grid.masters.forEach { master ->
                if (grid.masters.size > 1) {
                    item(key = "name:${master.staffId}") {
                        Text(
                            text = tenantUi.staffName(master.staffId) ?: stringResource(R.string.staff_unnamed),
                            style = MaterialTheme.typography.titleMedium,
                            modifier = Modifier.padding(top = spacing.small),
                        )
                    }
                }
                if (master.grid.isEmpty && grid.masters.size > 1) {
                    item(key = "off:${master.staffId}") {
                        Text(
                            text = stringResource(R.string.today_day_off),
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
                if (!master.grid.isEmpty) {
                    item(key = "grid:${master.staffId}") {
                        Column(verticalArrangement = Arrangement.spacedBy(spacing.gridGap)) {
                            master.grid.rows(columns).forEach { row ->
                                GridRow(row, columns) { segment ->
                                    GridTileView(
                                        segment = segment,
                                        staffId = master.staffId,
                                        zone = zone,
                                        canEdit = canEdit,
                                        actions = actions,
                                    )
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}

/** As many cells as fit at least [minCell] wide (larger fonts — wider cells), 3–8. */
internal fun gridColumns(width: Dp, minCell: Dp, gap: Dp): Int =
    ((width + gap) / (minCell + gap)).toInt().coerceIn(MIN_COLUMNS, MAX_COLUMNS)

/**
 * One row of tiles on exact columns: a tile of k cells is k cells and the gaps between them wide, so the cells of all
 * rows line up; every tile of a row is as high as the highest one.
 */
@Composable
private fun GridRow(segments: List<GridSegment>, columns: Int, tile: @Composable (GridSegment) -> Unit) {
    val gap = NailsTheme.spacing.gridGap
    val minHeight = NailsTheme.spacing.gridTileMinHeight
    Layout(
        content = { segments.forEach { tile(it) } },
        modifier = Modifier.fillMaxWidth(),
    ) { measurables, constraints ->
        val gapPx = gap.roundToPx()
        val width = constraints.maxWidth
        val cell = (width - gapPx * (columns - 1)).toFloat() / columns
        val widths = segments.map { (cell * it.cells + gapPx * (it.cells - 1)).roundToInt().coerceAtLeast(0) }
        val height = maxOf(minHeight.roundToPx(), measurables.zip(widths).maxOfOrNull { (it, w) -> it.minIntrinsicHeight(w) } ?: 0)
        val placeables = measurables.zip(widths).map { (it, w) -> it.measure(Constraints.fixed(w, height)) }
        layout(width, height) {
            var column = 0
            placeables.forEachIndexed { index, placeable ->
                placeable.placeRelative((column * (cell + gapPx)).roundToInt(), 0)
                column += segments[index].cells
            }
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun GridTileView(segment: GridSegment, staffId: String, zone: ZoneId, canEdit: Boolean, actions: SlotGridActions) {
    val tile = segment.tile
    val look = tile.look()
    val colors = look.colors(MaterialTheme.colorScheme)
    val spacing = NailsTheme.spacing
    val time = UkFormats.time(tile.start, zone)
    // Free time is booked online only (offline the button is there, inactive); past seats are not buttons.
    val free = tile is GridTile.Seat && tile.state != SeatState.Past || tile is GridTile.Gap && !tile.past
    val onClick: (() -> Unit)? = when {
        tile is GridTile.Booked -> ({ actions.onAppointment(tile.appointment.id) })
        tile is GridTile.Break || tile is GridTile.Off -> actions.onOpenSchedule
        free -> ({ actions.onBook(tile.start, staffId) })
        else -> null
    }
    val state = stringResource(tile.stateLabel())
    val tag = when (tile) {
        is GridTile.Booked -> TAG_APPOINTMENT_PREFIX + tile.appointment.id
        is GridTile.Seat -> TAG_SEAT_PREFIX + staffId + "_" + time
        is GridTile.Gap -> TAG_GAP_PREFIX + staffId + "_" + time
        is GridTile.Break -> TAG_BREAK_PREFIX + staffId + "_" + time
        is GridTile.Off -> null
    }
    val border = colors.border?.let { BorderStroke(if (colors.strongBorder) spacing.gridBorderStrong else spacing.gridBorder, it) }
    val surface: @Composable () -> Unit = {
        // Fills its cells: the tooltip's box around a seat must not make it smaller than its neighbours.
        val surfaceModifier = Modifier
            .fillMaxSize()
            .semantics { stateDescription = state }
            .then(if (tag != null) Modifier.testTag(tag) else Modifier)
        if (onClick != null) {
            Surface(
                onClick = onClick,
                enabled = !free || canEdit,
                shape = MaterialTheme.shapes.small,
                color = colors.container,
                contentColor = colors.content,
                border = border,
                modifier = surfaceModifier,
            ) { TileContent(tile, segment.cells, time, colors, zone) }
        } else {
            Surface(
                shape = MaterialTheme.shapes.small,
                color = colors.container,
                contentColor = colors.content,
                border = border,
                modifier = surfaceModifier,
            ) { TileContent(tile, segment.cells, time, colors, zone) }
        }
    }
    if (tile is GridTile.Seat && tile.state == SeatState.NotOpen) {
        // The full reason on a long press; the tile itself has room for a short one.
        TooltipBox(
            positionProvider = TooltipDefaults.rememberTooltipPositionProvider(TooltipAnchorPosition.Above),
            tooltip = { PlainTooltip { Text(state) } },
            state = rememberTooltipState(),
        ) { surface() }
    } else {
        surface()
    }
}

@Composable
private fun TileContent(tile: GridTile, cells: Int, time: String, colors: TileColors, zone: ZoneId) {
    val spacing = NailsTheme.spacing
    // A tile of one cell has room for the start only; a wider one shows the whole time.
    val wide = cells > 1
    val range = stringResource(R.string.grid_time_range, time, UkFormats.time(tile.end, zone))
    val until = stringResource(R.string.grid_until, UkFormats.time(tile.end, zone))
    Column(
        verticalArrangement = Arrangement.spacedBy(spacing.extraSmall / 2),
        modifier = Modifier.padding(horizontal = spacing.extraSmall * TILE_PADDING_STEPS, vertical = spacing.extraSmall / 2),
    ) {
        when (tile) {
            is GridTile.Seat -> {
                val (icon, label) = when (tile.state) {
                    SeatState.Open -> Icons.Filled.CheckCircle to stringResource(R.string.grid_seat_open)
                    SeatState.NotOpen -> Icons.Filled.Lock to stringResource(tile.reason.shortLabel())
                    SeatState.Unknown -> Icons.Filled.Add to stringResource(R.string.grid_seat_free)
                    SeatState.Past -> null to stringResource(UiR.string.grid_seat_past)
                }
                TitleWithIcon(time, icon, colors)
                Supporting(label, colors)
            }
            is GridTile.Gap -> {
                TitleWithIcon(time, null, colors)
                val minutes = Duration.between(tile.start, tile.end).toMinutes().toInt()
                Supporting(stringResource(R.string.grid_gap, durationText(minutes)), colors)
            }
            is GridTile.Booked -> {
                val appointment = tile.appointment
                val start = UkFormats.time(appointment.startsAt, zone)
                TitleWithIcon(
                    if (wide) stringResource(R.string.grid_time_range, start, UkFormats.time(appointment.endsAt, zone)) else start,
                    null,
                    colors,
                )
                val name = appointment.clientName ?: stringResource(R.string.today_client_unknown)
                Text(
                    // One cell: the first name, as the master calls the client; the full one for TalkBack and in the details.
                    text = if (wide) name else name.substringBefore(' '),
                    style = MaterialTheme.typography.labelLarge,
                    maxLines = 1,
                    overflow = TextOverflow.Ellipsis,
                    modifier = if (wide) Modifier else Modifier.semantics { contentDescription = name },
                )
                val status = when {
                    tile.outsideHours -> stringResource(R.string.grid_outside_hours)
                    tile.phase == Phase.Current && appointment.status == AppointmentStatus.Confirmed -> stringResource(R.string.phase_current)
                    else -> appointment.status.labelRes()?.let { stringResource(it) }
                }
                val details = listOfNotNull(status, appointment.serviceNames.joinToString(", ").takeIf { it.isNotEmpty() })
                if (details.isNotEmpty()) Supporting(details.joinToString(" · "), colors)
            }
            is GridTile.Break -> {
                TitleWithIcon(time, NailsIcons.Break, colors)
                Text(stringResource(R.string.grid_break), style = MaterialTheme.typography.labelLarge, maxLines = 1, overflow = TextOverflow.Ellipsis)
                Supporting(if (wide) range else until, colors)
            }
            is GridTile.Off -> {
                TitleWithIcon(time, null, colors)
                Text(stringResource(R.string.grid_off), style = MaterialTheme.typography.labelLarge, maxLines = 1, overflow = TextOverflow.Ellipsis)
                Supporting(if (wide) range else until, colors)
            }
        }
    }
}

@Composable
private fun TitleWithIcon(text: String, icon: ImageVector?, colors: TileColors) {
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.extraSmall)) {
        Text(
            text = text,
            style = MaterialTheme.typography.titleSmall,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            modifier = Modifier.weight(1f, fill = false),
        )
        if (icon != null) Icon(icon, contentDescription = null, tint = colors.content, modifier = Modifier.size(NailsTheme.spacing.gridIconSize))
    }
}

/**
 * The second line of a tile: up to two lines, never cut inside a word («притриман/о», «Експрес-ма/нікюр»). A compound
 * word may break after its hyphen; a word wider than the cell puts the text on one line with an ellipsis (the full
 * text is in the details, the tooltip and for TalkBack).
 */
@Composable
private fun Supporting(text: String, colors: TileColors) {
    val shown = remember(text) { text.breakableAfterHyphens() }
    var oneLine by remember(text) { mutableStateOf(false) }
    Text(
        text = shown,
        style = MaterialTheme.typography.labelSmall,
        color = colors.supporting,
        maxLines = if (oneLine) 1 else 2,
        overflow = TextOverflow.Ellipsis,
        onTextLayout = { layout -> if (!oneLine && layout.breaksInsideWord(shown)) oneLine = true },
    )
}

/** A zero-width space after a hyphen between letters: the line may break there («Експрес-» / «манікюр»). */
internal fun String.breakableAfterHyphens(): String = replace(HYPHEN_IN_WORD, "-$ZERO_WIDTH_SPACE")

/** Whether a line of [text] ends inside a word: a letter or digit on both sides of the break. */
internal fun TextLayoutResult.breaksInsideWord(text: String): Boolean = (0 until lineCount - 1).any { line ->
    val end = getLineEnd(line)
    end in 1 until text.length && text[end - 1].isLetterOrDigit() && text[end].isLetterOrDigit()
}

private const val ZERO_WIDTH_SPACE = '\u200B'
private val HYPHEN_IN_WORD = Regex("(?<=\\p{L})-(?=\\p{L})")

/** The day at a glance: appointments, free time, seats open for clients; the nearest free window and the breaks. */
@Composable
private fun GridSummary(grid: DayGrid, zone: ZoneId, tenantUi: TenantUi) {
    val summary = grid.summary
    val spacing = NailsTheme.spacing
    OutlinedCard(modifier = Modifier
        .fillMaxWidth()
        .testTag(TAG_GRID_SUMMARY)) {
        // Compact: on a 360 × 640 phone a busy day's three rows of tiles must end above the «Новий запис» button.
        Column(
            Modifier.padding(horizontal = spacing.medium, vertical = spacing.small),
            verticalArrangement = Arrangement.spacedBy(spacing.extraSmall),
        ) {
            Row(horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
                Stat(summary.appointments.toString(), stringResource(R.string.grid_summary_appointments), Modifier.weight(1f))
                Stat(
                    if (summary.freeMinutes > 0) durationText(summary.freeMinutes.toInt()) else stringResource(R.string.grid_summary_none),
                    stringResource(R.string.grid_summary_free),
                    Modifier.weight(1f),
                )
                Stat(
                    summary.openForClients?.toString() ?: stringResource(R.string.grid_summary_none),
                    stringResource(R.string.grid_summary_open),
                    Modifier.weight(1f),
                )
            }
            val nearest = summary.nearestFree
            Text(
                text = when {
                    nearest == null -> stringResource(R.string.grid_summary_no_free)
                    grid.masters.size > 1 -> stringResource(
                        R.string.grid_summary_nearest_master,
                        nearest.text(zone),
                        summary.nearestFreeStaffId?.let(tenantUi::staffName) ?: stringResource(R.string.staff_unnamed),
                    )
                    else -> stringResource(R.string.grid_summary_nearest, nearest.text(zone))
                },
                style = MaterialTheme.typography.bodyMedium,
            )
            grid.single?.let { master ->
                Text(
                    text = when {
                        master.grid.isDayOff -> stringResource(R.string.grid_summary_day_off)
                        summary.breaks.isEmpty() -> stringResource(R.string.grid_summary_no_breaks)
                        else -> stringResource(R.string.grid_summary_breaks, summary.breaks.map { it.text(zone) }.joinToString(", "))
                    },
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        }
    }
}

@Composable
private fun Stat(value: String, label: String, modifier: Modifier = Modifier) {
    Column(modifier) {
        Text(value, style = MaterialTheme.typography.titleMedium)
        Text(label, style = MaterialTheme.typography.labelMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

@Composable
private fun TimeSpan.text(zone: ZoneId): String = stringResource(R.string.grid_time_range, UkFormats.time(start, zone), UkFormats.time(end, zone))

/**
 * What "open for clients" means today: the reference service (with «Інша послуга»), why clients cannot book online,
 * or that the states are not known (loading, offline, an error).
 */
@Composable
private fun GridStates(grid: DayGrid, tenantUi: TenantUi, services: List<Service>, canEdit: Boolean, onSelectService: (String?) -> Unit) {
    val lines: List<String> = when (val slots = grid.slots) {
        SlotsInfo.Loading -> listOf(stringResource(R.string.grid_states_loading))
        SlotsInfo.Offline -> listOf(stringResource(R.string.grid_states_offline))
        is SlotsInfo.Failed -> listOf(stringResource(R.string.grid_states_failed, slots.error.text()))
        is SlotsInfo.Known -> {
            val described = grid.masters.map { it.describe() }
            if (described.distinct().size == 1) {
                listOf(described.first())
            } else {
                grid.masters.zip(described).map { (master, text) ->
                    stringResource(R.string.grid_master_line, tenantUi.staffName(master.staffId) ?: stringResource(R.string.staff_unnamed), text)
                }
            }
        }
    }
    val canChoose = canEdit && grid.slots is SlotsInfo.Known && services.isNotEmpty()
    Row(verticalAlignment = Alignment.CenterVertically, modifier = Modifier.testTag(TAG_GRID_STATES)) {
        Column(Modifier.weight(1f)) {
            lines.forEach { line ->
                Text(line, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
        }
        if (canChoose) {
            var expanded by remember { mutableStateOf(false) }
            Box {
                TextButton(onClick = { expanded = true }, modifier = Modifier.testTag(TAG_GRID_SERVICE)) {
                    Text(stringResource(R.string.grid_service_change))
                }
                DropdownMenu(expanded = expanded, onDismissRequest = { expanded = false }) {
                    DropdownMenuItem(
                        text = { Text(stringResource(R.string.grid_service_default)) },
                        onClick = {
                            expanded = false
                            onSelectService(null)
                        },
                        trailingIcon = if (grid.chosenServiceId == null) ({ Icon(Icons.Filled.CheckCircle, contentDescription = null) }) else null,
                    )
                    services.forEach { service ->
                        DropdownMenuItem(
                            text = { Text("${service.name} · ${durationText(service.durationMin)}") },
                            onClick = {
                                expanded = false
                                onSelectService(service.id)
                            },
                            trailingIcon = if (grid.chosenServiceId == service.id) ({ Icon(Icons.Filled.CheckCircle, contentDescription = null) }) else null,
                        )
                    }
                }
            }
        }
    }
}

@Composable
private fun MasterGrid.describe(): String {
    val service = service
    val off = onlineBooking?.offLabel()
    return when {
        off != null && onlineBooking == OnlineBooking.ServiceNotOnline && service != null -> stringResource(off, service.name)
        off != null && onlineBooking == OnlineBooking.ServiceNotOnline -> stringResource(R.string.grid_booking_off_unknown)
        off != null -> stringResource(off)
        service == null -> stringResource(R.string.grid_service_none)
        else -> stringResource(R.string.grid_service, service.name, durationText(service.durationMin))
    }
}

/** Only the states on screen today, in a fixed order; each with a sample of its tile. */
@Composable
private fun GridLegend(looks: Set<TileLook>) {
    val spacing = NailsTheme.spacing
    val shown = TileLook.entries.filter { it in looks }.distinctBy { it.legend }
    FlowRow(
        horizontalArrangement = Arrangement.spacedBy(spacing.medium),
        verticalArrangement = Arrangement.spacedBy(spacing.extraSmall),
        modifier = Modifier
            .fillMaxWidth()
            .testTag(TAG_GRID_LEGEND),
    ) {
        shown.forEach { look ->
            val colors = look.colors(MaterialTheme.colorScheme)
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(spacing.extraSmall)) {
                Box(
                    modifier = Modifier
                        .size(spacing.gridIconSize)
                        .background(colors.container, MaterialTheme.shapes.extraSmall)
                        .then(
                            colors.border?.let {
                                Modifier.border(if (colors.strongBorder) spacing.gridBorderStrong else spacing.gridBorder, it, MaterialTheme.shapes.extraSmall)
                            } ?: Modifier,
                        ),
                )
                Text(stringResource(look.legend), style = MaterialTheme.typography.labelMedium)
            }
        }
    }
}

/** Side padding of a tile: one and a half of the smallest spacing, so a short reason fits a cell of a 360 dp phone. */
private const val TILE_PADDING_STEPS = 1.5f
private const val MIN_COLUMNS = 3
private const val MAX_COLUMNS = 8

internal const val TAG_GRID = "grid_day"
internal const val TAG_GRID_LIST = "grid_list"
internal const val TAG_GRID_SUMMARY = "grid_summary"
internal const val TAG_GRID_STATES = "grid_states"
internal const val TAG_GRID_SERVICE = "grid_service"
internal const val TAG_GRID_LEGEND = "grid_legend"
internal const val TAG_SEAT_PREFIX = "seat_"
internal const val TAG_GAP_PREFIX = "gap_"
internal const val TAG_BREAK_PREFIX = "break_"
