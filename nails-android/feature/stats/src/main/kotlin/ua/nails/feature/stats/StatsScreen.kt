package ua.nails.feature.stats

import androidx.annotation.StringRes
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowLeft
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowRight
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.tooling.preview.Preview
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.CreditState
import ua.nails.core.model.CreditUsage
import ua.nails.core.model.SourceCount
import ua.nails.core.model.StatsSummary
import ua.nails.core.ui.appointment.labelRes
import ua.nails.core.ui.appointment.referralLabelRes
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.FormSectionTitle
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.format.text
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

@Composable
fun StatsRoute(viewModel: StatsViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { viewModel.onHidden() }
    }
    StatsScreen(
        state = state,
        onBack = { navigator.goBack() },
        onPeriod = viewModel::selectPeriod,
        onPrevious = viewModel::previous,
        onNext = viewModel::next,
        onStaff = viewModel::selectStaff,
        onRetry = viewModel::retry,
    )
}

/**
 * «Статистика» (architecture 10.4): period chips with arrows, studio owner's master chips, then plain rows — records,
 * money, clients, top services, where the bookings came from (QR, link and Instagram apart) and the credits in percent.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun StatsScreen(
    state: StatsUiState,
    onBack: () -> Unit = {},
    onPeriod: (StatsPeriod) -> Unit = {},
    onPrevious: () -> Unit = {},
    onNext: () -> Unit = {},
    onStaff: (String?) -> Unit = {},
    onRetry: () -> Unit = {},
) {
    val network = LocalNetworkStatus.current
    val spacing = NailsTheme.spacing
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = onBack) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.stats_back)) }
                },
                title = { Text(stringResource(R.string.stats_title)) },
            )
        },
    ) { padding ->
        Column(Modifier.padding(padding).fillMaxSize()) {
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = ZoneId.systemDefault(), today = LocalDate.now())
            Row(
                horizontalArrangement = Arrangement.spacedBy(spacing.small),
                modifier = Modifier.padding(horizontal = spacing.medium),
            ) {
                StatsPeriod.entries.forEach { period ->
                    FilterChip(
                        selected = state.period == period,
                        onClick = { onPeriod(period) },
                        label = { Text(stringResource(period.label())) },
                        modifier = Modifier.testTag(TAG_STATS_PERIOD_PREFIX + period.name),
                    )
                }
            }
            Row(verticalAlignment = Alignment.CenterVertically, modifier = Modifier.fillMaxWidth().padding(horizontal = spacing.small)) {
                IconButton(onClick = onPrevious, modifier = Modifier.testTag(TAG_STATS_PREVIOUS)) {
                    Icon(Icons.AutoMirrored.Filled.KeyboardArrowLeft, contentDescription = stringResource(R.string.stats_previous))
                }
                Text(
                    text = periodLabel(state),
                    style = MaterialTheme.typography.titleMedium,
                    textAlign = TextAlign.Center,
                    modifier = Modifier.weight(1f).testTag(TAG_STATS_PERIOD_LABEL),
                )
                IconButton(onClick = onNext, enabled = !state.isCurrent, modifier = Modifier.testTag(TAG_STATS_NEXT)) {
                    Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = stringResource(R.string.stats_next))
                }
            }
            if (state.tenantUi.showsStudioControls) {
                Row(
                    horizontalArrangement = Arrangement.spacedBy(spacing.small),
                    modifier = Modifier.horizontalScroll(rememberScrollState()).padding(horizontal = spacing.medium),
                ) {
                    FilterChip(selected = state.staffFilter == null, onClick = { onStaff(null) }, label = { Text(stringResource(R.string.stats_all_staff)) })
                    state.tenantUi.staff.forEach { member ->
                        FilterChip(
                            selected = state.staffFilter == member.id,
                            onClick = { onStaff(member.id) },
                            label = { Text(member.displayName) },
                            modifier = Modifier.testTag(TAG_STATS_STAFF_PREFIX + member.id),
                        )
                    }
                }
            }
            val summary = state.shown ?: state.summary
            if (state.isLoading && summary != null) LinearProgressIndicator(Modifier.fillMaxWidth())
            when {
                summary == null && state.error != null -> StateMessage(text = state.error.text(), actionLabel = stringResource(R.string.stats_retry), onAction = onRetry)
                summary == null -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                else -> StatsList(summary, state.usage)
            }
        }
    }
}

@Composable
private fun StatsList(summary: StatsSummary, usage: CreditUsage?) {
    val spacing = NailsTheme.spacing
    val section = Modifier.widthIn(max = spacing.formMaxWidth).padding(horizontal = spacing.medium)
    LazyColumn(Modifier.fillMaxSize().testTag(TAG_STATS_LIST)) {
        usage?.let { item { CreditsItem(it) } }

        item { FormSectionTitle(stringResource(R.string.stats_appointments), section) }
        item { StatRow(R.string.stats_total, summary.appointments.total.toString(), tag = TAG_STATS_TOTAL) }
        item { StatRow(R.string.stats_completed, summary.appointments.completed.toString()) }
        item { StatRow(R.string.stats_confirmed, summary.appointments.confirmed.toString()) }
        if (summary.appointments.pending > 0) item { StatRow(R.string.stats_pending, summary.appointments.pending.toString()) }
        item {
            val c = summary.cancellations
            StatRow(
                R.string.stats_cancelled,
                summary.appointments.cancelled.toString(),
                supporting = if (c.total > 0) stringResource(R.string.stats_cancelled_by, c.byClient, c.byStaff, c.byOther) else null,
                tag = TAG_STATS_CANCELLED,
            )
        }
        if (summary.appointments.declined > 0) item { StatRow(R.string.stats_declined, summary.appointments.declined.toString()) }
        item { StatRow(R.string.stats_no_show, summary.appointments.noShow.toString()) }

        item { FormSectionTitle(stringResource(R.string.stats_money), section) }
        item { StatRow(R.string.stats_revenue, summary.revenue.text(), tag = TAG_STATS_REVENUE) }
        item { StatRow(R.string.stats_average_check, summary.averageCheck?.text() ?: stringResource(R.string.stats_none)) }
        item { FormHint(stringResource(R.string.stats_money_hint), section) }

        item { FormSectionTitle(stringResource(R.string.stats_clients), section) }
        item { StatRow(R.string.stats_clients_new, summary.clients.new.toString()) }
        item { StatRow(R.string.stats_clients_returning, summary.clients.returning.toString()) }

        item { FormSectionTitle(stringResource(R.string.stats_top_services), section) }
        if (summary.topServices.isEmpty()) item { FormHint(stringResource(R.string.stats_top_services_empty), section) }
        items(summary.topServices, key = { "top-${it.serviceId}" }) { service ->
            ListItem(
                trailingContent = { Text(pluralStringResource(R.plurals.stats_visits, service.visits, service.visits)) },
            ) { Text(service.name) }
        }

        item { FormSectionTitle(stringResource(R.string.stats_sources), section) }
        if (summary.sources.isEmpty()) item { FormHint(stringResource(R.string.stats_sources_empty), section) }
        items(summary.sources, key = { "source-${it.source.apiValue}-${it.referralSrc}" }) { source ->
            SourceRow(source, summary.appointments.total)
        }
        item { FormHint(stringResource(R.string.stats_sources_hint), section.padding(bottom = spacing.medium)) }
    }
}

@Composable
private fun SourceRow(source: SourceCount, total: Int) {
    val channel = stringResource(source.source.labelRes())
    val label = source.referralSrc?.let(::referralLabelRes)?.let { stringResource(R.string.stats_source_with_referral, channel, stringResource(it)) }
        ?: source.referralSrc?.let { stringResource(R.string.stats_source_with_referral, channel, it) }
        ?: channel
    val percent = if (total > 0) source.appointments * PERCENT / total else 0
    ListItem(
        modifier = Modifier.testTag(TAG_SOURCE_PREFIX + source.source.apiValue + (source.referralSrc?.let { "_$it" } ?: "")),
        trailingContent = { Text(stringResource(R.string.stats_source_count, source.appointments, percent)) },
    ) { Text(label) }
}

@Composable
private fun StatRow(@StringRes label: Int, value: String, supporting: String? = null, tag: String? = null) {
    ListItem(
        modifier = if (tag != null) Modifier.testTag(tag) else Modifier,
        supportingContent = supporting?.let { { Text(it) } },
        trailingContent = { Text(value, style = MaterialTheme.typography.titleMedium) },
    ) { Text(stringResource(label)) }
}

/** Percent only, never sums (ТЗ «Білінг»). */
@Composable
private fun CreditsItem(usage: CreditUsage) {
    ListItem(
        modifier = Modifier.testTag(TAG_STATS_CREDITS),
        overlineContent = { Text(stringResource(R.string.stats_credits)) },
        supportingContent = {
            Column(verticalArrangement = Arrangement.spacedBy(NailsTheme.spacing.extraSmall)) {
                LinearProgressIndicator(progress = { usage.remainingPercent / PERCENT.toFloat() }, modifier = Modifier.fillMaxWidth())
                Text(
                    stringResource(
                        when {
                            usage.state == CreditState.Exhausted -> R.string.stats_credits_exhausted
                            usage.aiDailyLimitReached -> R.string.stats_credits_daily_limit
                            usage.state == CreditState.Low || usage.state == CreditState.Critical -> R.string.stats_credits_low
                            else -> R.string.stats_credits_ok
                        },
                    ),
                )
            }
        },
    ) { Text(stringResource(R.string.stats_credits_left, usage.remainingPercent)) }
}

@Composable
private fun periodLabel(state: StatsUiState): String {
    val start = state.start ?: return ""
    val end = state.end ?: return ""
    return when (state.period) {
        StatsPeriod.Week -> UkFormats.dateRange(start, end, state.today ?: start)
        StatsPeriod.Month -> MONTH.format(start).replaceFirstChar { it.titlecase(UkFormats.UK) }
        StatsPeriod.Year -> start.year.toString()
    }
}

private val MONTH: DateTimeFormatter = DateTimeFormatter.ofPattern("LLLL yyyy", UkFormats.UK)

@StringRes
private fun StatsPeriod.label(): Int = when (this) {
    StatsPeriod.Week -> R.string.stats_period_week
    StatsPeriod.Month -> R.string.stats_period_month
    StatsPeriod.Year -> R.string.stats_period_year
}

private const val PERCENT = 100

const val TAG_STATS_LIST = "stats_list"
const val TAG_STATS_TOTAL = "stats_total"
const val TAG_STATS_CANCELLED = "stats_cancelled"
const val TAG_STATS_REVENUE = "stats_revenue"
const val TAG_STATS_CREDITS = "stats_credits"
const val TAG_STATS_PREVIOUS = "stats_previous"
const val TAG_STATS_NEXT = "stats_next"
const val TAG_STATS_PERIOD_LABEL = "stats_period_label"
const val TAG_STATS_PERIOD_PREFIX = "stats_period_"
const val TAG_STATS_STAFF_PREFIX = "stats_staff_"
const val TAG_SOURCE_PREFIX = "stats_source_"

@Preview(showBackground = true)
@Composable
private fun StatsScreenPreview() {
    NailsTheme {
        StatsScreen(state = StatsUiState(start = LocalDate.of(2026, 12, 1), today = LocalDate.of(2026, 12, 7)))
    }
}
