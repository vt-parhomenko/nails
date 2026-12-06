package ua.nails.feature.schedule

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.Search
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextOverflow
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.Appointment
import ua.nails.core.ui.appointment.labelColor
import ua.nails.core.ui.appointment.labelRes
import ua.nails.core.ui.error.text
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.navigation.AppointmentKey
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.tenant.LocalTenantUi

@Composable
fun AppointmentsRoute(filter: AppointmentsFilter) {
    val viewModel = hiltViewModel<AppointmentsViewModel, AppointmentsViewModel.Factory>(creationCallback = { it.create(filter) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { viewModel.onHidden() }
    }
    AppointmentsScreen(
        state = state,
        effects = viewModel.effects,
        onBack = { navigator.goBack() },
        onSelectFilter = viewModel::selectFilter,
        onSelectStaff = viewModel::selectStaff,
        onQueryChange = viewModel::onQueryChange,
        onRetry = viewModel::reload,
        onLoadMore = viewModel::loadMore,
        onOpen = { navigator.navigate(AppointmentKey(it)) },
    )
}

/** "Записи" (architecture 10.4): filter chips, search, the list by day; online only. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun AppointmentsScreen(
    state: AppointmentsUiState,
    effects: Flow<AppointmentsEffect> = emptyFlow(),
    onBack: () -> Unit = {},
    onSelectFilter: (AppointmentsFilter) -> Unit = {},
    onSelectStaff: (String?) -> Unit = {},
    onQueryChange: (String) -> Unit = {},
    onRetry: () -> Unit = {},
    onLoadMore: () -> Unit = {},
    onOpen: (String) -> Unit = {},
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val tenantUi = LocalTenantUi.current
    val spacing = NailsTheme.spacing
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is AppointmentsEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
            }
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = onBack) {
                        Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back))
                    }
                },
                title = { Text(stringResource(R.string.appointments_title)) },
            )
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(
            Modifier
                .padding(padding)
                .fillMaxSize(),
        ) {
            OutlinedTextField(
                value = state.query,
                onValueChange = onQueryChange,
                leadingIcon = { Icon(Icons.Filled.Search, contentDescription = null) },
                placeholder = { Text(stringResource(R.string.appointments_search)) },
                singleLine = true,
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(horizontal = spacing.medium)
                    .testTag(TAG_APPOINTMENTS_SEARCH),
            )
            LazyRow(
                contentPadding = PaddingValues(horizontal = spacing.medium, vertical = spacing.small),
                horizontalArrangement = Arrangement.spacedBy(spacing.small),
            ) {
                items(AppointmentsFilter.entries) { filter ->
                    FilterChip(
                        selected = state.filter == filter,
                        onClick = { onSelectFilter(filter) },
                        label = { Text(stringResource(filter.labelRes())) },
                        modifier = Modifier.testTag(TAG_FILTER_PREFIX + filter.name),
                    )
                }
            }
            if (tenantUi.showsStudioControls && tenantUi.staff.size > 1) {
                StaffFilterChips(staff = tenantUi.staff, selected = state.staffFilter, onSelect = onSelectStaff)
            }
            if (state.isLoading && state.loaded.isNotEmpty()) LinearProgressIndicator(Modifier.fillMaxWidth())
            val zone = state.zone
            val today = state.today
            when {
                state.loaded.isEmpty() && state.isLoading -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
                    CircularProgressIndicator()
                }
                state.loaded.isEmpty() && state.error != null -> StateMessage(
                    text = state.error.text(),
                    actionLabel = stringResource(R.string.today_retry),
                    onAction = onRetry,
                )
                zone != null && today != null -> AppointmentsList(state, zone, today, onLoadMore, onOpen)
            }
        }
    }
}

@Composable
private fun AppointmentsList(
    state: AppointmentsUiState,
    zone: ZoneId,
    today: LocalDate,
    onLoadMore: () -> Unit,
    onOpen: (String) -> Unit,
) {
    val tenantUi = LocalTenantUi.current
    val visible = state.visible
    val byDay = visible.groupBy { it.startsAt.atZoneSameInstant(zone).toLocalDate() }
    LazyColumn(Modifier.fillMaxSize().testTag(TAG_APPOINTMENTS_LIST)) {
        if (visible.isEmpty()) {
            item(key = "empty") { StateMessage(text = stringResource(R.string.appointments_empty)) }
        }
        byDay.forEach { (date, list) ->
            item(key = "day:$date") {
                Text(
                    UkFormats.weekdayDayMonth(date, today),
                    style = MaterialTheme.typography.titleSmall,
                    color = MaterialTheme.colorScheme.primary,
                    modifier = Modifier.padding(
                        start = NailsTheme.spacing.medium,
                        end = NailsTheme.spacing.medium,
                        top = NailsTheme.spacing.medium,
                    ),
                )
            }
            items(list, key = { it.id }) { appointment -> AppointmentRow(appointment, zone, tenantUi.showsStudioControls, onOpen) }
        }
        if (state.canLoadMore) {
            item(key = "more") {
                Box(
                    Modifier
                        .fillMaxWidth()
                        .padding(NailsTheme.spacing.medium),
                    contentAlignment = Alignment.Center,
                ) {
                    OutlinedButton(onClick = onLoadMore, enabled = !state.isLoading, modifier = Modifier.testTag(TAG_LOAD_MORE)) {
                        Text(stringResource(if (state.filter.isNewestFirst) R.string.appointments_more_earlier else R.string.appointments_more_later))
                    }
                }
            }
        }
    }
}

@Composable
private fun AppointmentRow(appointment: Appointment, zone: ZoneId, showMaster: Boolean, onOpen: (String) -> Unit) {
    val tenantUi = LocalTenantUi.current
    val master = if (showMaster) appointment.staffId?.let { tenantUi.staffName(it) } else null
    ListItem(
        leadingContent = {
            Column {
                Text(UkFormats.time(appointment.startsAt, zone), style = MaterialTheme.typography.titleMedium)
                Text(
                    UkFormats.time(appointment.endsAt, zone),
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        },
        overlineContent = master?.let { { Text(it) } },
        supportingContent = {
            Column {
                if (appointment.services.isNotEmpty()) Text(appointment.services.joinToString(", "), maxLines = 2, overflow = TextOverflow.Ellipsis)
                appointment.status.labelRes()?.let {
                    Text(stringResource(it), style = MaterialTheme.typography.labelLarge, color = appointment.status.labelColor())
                }
            }
        },
        modifier = Modifier
            .clickable { onOpen(appointment.id) }
            .testTag(TAG_APPOINTMENT_ROW_PREFIX + appointment.id),
    ) {
        Text(appointment.clientName ?: stringResource(R.string.today_client_unknown), maxLines = 1, overflow = TextOverflow.Ellipsis)
    }
}

private fun AppointmentsFilter.labelRes(): Int = when (this) {
    AppointmentsFilter.Pending -> R.string.filter_pending
    AppointmentsFilter.Upcoming -> R.string.filter_upcoming
    AppointmentsFilter.Past -> R.string.filter_past
    AppointmentsFilter.Cancelled -> R.string.filter_cancelled
}

internal const val TAG_APPOINTMENTS_SEARCH = "appointments_search"
internal const val TAG_APPOINTMENTS_LIST = "appointments_list"
internal const val TAG_FILTER_PREFIX = "appointments_filter_"
internal const val TAG_LOAD_MORE = "appointments_more"
internal const val TAG_APPOINTMENT_ROW_PREFIX = "appointments_row_"
