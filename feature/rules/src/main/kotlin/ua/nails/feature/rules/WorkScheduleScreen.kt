package ua.nails.feature.rules

import androidx.compose.foundation.clickable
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
import androidx.compose.material.icons.filled.Add
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedCard
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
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
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.DayOfWeek
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.ScheduleException
import ua.nails.core.model.WeeklyTemplate
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.FormSectionTitle
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

@Composable
fun WorkScheduleRoute(viewModel: WorkScheduleViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { viewModel.onHidden() }
    }
    WorkScheduleScreen(
        state = state,
        effects = viewModel.effects,
        onBack = { navigator.goBack() },
        onRetry = viewModel::reload,
        onSelectStaff = viewModel::selectStaff,
        onEditTemplate = { staffId, templateId -> navigator.navigate(WeeklyTemplateKey(staffId, templateId)) },
        onOpenException = { staffId, exceptionId -> navigator.navigate(ScheduleExceptionKey(staffId, exceptionId)) },
    )
}

/**
 * «Графік роботи» (architecture 10.4): the weekly template (the version in force and later ones) and the exceptions
 * from today on. The studio owner picks the master with chips. Changing it needs the server.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun WorkScheduleScreen(
    state: WorkScheduleUiState,
    effects: Flow<WorkScheduleEffect> = emptyFlow(),
    onBack: () -> Unit = {},
    onRetry: () -> Unit = {},
    onSelectStaff: (String) -> Unit = {},
    onEditTemplate: (staffId: String, templateId: String?) -> Unit = { _, _ -> },
    onOpenException: (staffId: String, exceptionId: String?) -> Unit = { _, _ -> },
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val spacing = NailsTheme.spacing
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is WorkScheduleEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
            }
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = onBack) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back)) }
                },
                title = { Text(stringResource(R.string.schedule_title)) },
            )
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(
            Modifier
                .padding(padding)
                .fillMaxSize(),
        ) {
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = ZoneId.systemDefault(), today = LocalDate.now())
            if (state.staff.isNotEmpty()) {
                Row(
                    horizontalArrangement = Arrangement.spacedBy(spacing.small),
                    modifier = Modifier
                        .horizontalScroll(rememberScrollState())
                        .padding(horizontal = spacing.medium)
                        .testTag(TAG_STAFF_CHIPS),
                ) {
                    state.staff.forEach { member ->
                        FilterChip(selected = member.id == state.staffId, onClick = { onSelectStaff(member.id) }, label = { Text(member.displayName) })
                    }
                }
            }
            if (state.isLoading && state.loaded) LinearProgressIndicator(Modifier.fillMaxWidth())
            val staffId = state.staffId
            val today = state.today
            when {
                state.loadError != null && !state.loaded -> StateMessage(
                    text = if (staffId == null) stringResource(R.string.schedule_no_staff) else state.loadError.text(),
                    actionLabel = stringResource(R.string.retry),
                    onAction = onRetry,
                )
                !state.loaded || staffId == null || today == null ->
                    Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                else -> LazyColumn(
                    modifier = Modifier
                        .fillMaxSize()
                        .testTag(TAG_SCHEDULE_LIST),
                ) {
                    item {
                        Column(Modifier.padding(horizontal = spacing.medium).widthIn(max = spacing.formMaxWidth)) {
                            FormSectionTitle(stringResource(R.string.schedule_weekly))
                            FormHint(stringResource(R.string.schedule_weekly_hint))
                        }
                    }
                    val current = state.current
                    if (current == null && state.later.isEmpty()) {
                        item {
                            Column(
                                Modifier.padding(spacing.medium),
                                verticalArrangement = Arrangement.spacedBy(spacing.small),
                            ) {
                                Text(stringResource(R.string.schedule_weekly_empty), style = MaterialTheme.typography.bodyMedium)
                                Button(
                                    onClick = { onEditTemplate(staffId, null) },
                                    enabled = network.canEdit,
                                    modifier = Modifier.testTag(TAG_TEMPLATE_EDIT),
                                ) { Text(stringResource(R.string.schedule_weekly_set)) }
                            }
                        }
                    }
                    current?.let { version ->
                        item(key = version.id) {
                            TemplateCard(
                                template = version,
                                title = version.validTo?.let { stringResource(R.string.schedule_version_until, UkFormats.dayMonth(it, today)) }
                                    ?: stringResource(R.string.schedule_version_now),
                                canEdit = network.canEdit,
                                onEdit = { onEditTemplate(staffId, version.id) },
                                modifier = Modifier.testTag(TAG_TEMPLATE_EDIT),
                            )
                        }
                    }
                    items(state.later, key = { it.id }) { version ->
                        TemplateCard(
                            template = version,
                            title = stringResource(R.string.schedule_version_from, UkFormats.dayMonth(version.validFrom, today)),
                            canEdit = network.canEdit,
                            onEdit = { onEditTemplate(staffId, version.id) },
                        )
                    }
                    item {
                        Row(
                            verticalAlignment = Alignment.CenterVertically,
                            modifier = Modifier.padding(horizontal = spacing.medium),
                        ) {
                            FormSectionTitle(stringResource(R.string.schedule_exceptions), Modifier.weight(1f))
                            TextButton(
                                onClick = { onOpenException(staffId, null) },
                                enabled = network.canEdit,
                                modifier = Modifier.testTag(TAG_EXCEPTION_ADD),
                            ) {
                                Icon(Icons.Filled.Add, contentDescription = null)
                                Text(stringResource(R.string.schedule_exception_add))
                            }
                        }
                        FormHint(stringResource(R.string.schedule_exceptions_hint), Modifier.padding(horizontal = spacing.medium))
                    }
                    if (state.exceptions.isEmpty()) {
                        item {
                            Text(
                                stringResource(R.string.schedule_exceptions_empty),
                                style = MaterialTheme.typography.bodyMedium,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                                modifier = Modifier.padding(spacing.medium),
                            )
                        }
                    }
                    items(state.exceptions, key = { it.id }) { exception ->
                        ExceptionItem(exception, today, onClick = { onOpenException(staffId, exception.id) })
                        HorizontalDivider()
                    }
                }
            }
        }
    }
}

@Composable
private fun TemplateCard(template: WeeklyTemplate, title: String, canEdit: Boolean, onEdit: () -> Unit, modifier: Modifier = Modifier) {
    val spacing = NailsTheme.spacing
    OutlinedCard(
        modifier = Modifier
            .padding(horizontal = spacing.medium, vertical = spacing.small)
            .widthIn(max = spacing.formMaxWidth)
            .fillMaxWidth(),
    ) {
        Column(Modifier.padding(spacing.medium), verticalArrangement = Arrangement.spacedBy(spacing.extraSmall)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(title, style = MaterialTheme.typography.titleSmall, modifier = Modifier.weight(1f))
                TextButton(onClick = onEdit, enabled = canEdit, modifier = modifier) { Text(stringResource(R.string.action_change)) }
            }
            DayOfWeek.entries.forEach { day ->
                Row(horizontalArrangement = Arrangement.spacedBy(spacing.medium)) {
                    Text(day.shortName(), style = MaterialTheme.typography.bodyMedium, modifier = Modifier.widthIn(min = spacing.extraLarge))
                    Text(
                        intervalsText(template.intervalsOf(day)),
                        style = MaterialTheme.typography.bodyMedium,
                        color = if (template.intervalsOf(day).isEmpty()) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface,
                    )
                }
            }
        }
    }
}

@Composable
private fun ExceptionItem(exception: ScheduleException, today: LocalDate, onClick: () -> Unit) {
    val details = buildList {
        if (exception.mode.allowsIntervals) add(intervalsText(exception.intervals))
        exception.note?.let { add(it) }
        if (exception.source == SOURCE_AGENT) add(stringResource(R.string.exception_from_agent))
    }
    ListItem(
        modifier = Modifier
            .clickable(onClick = onClick)
            .testTag(TAG_EXCEPTION_PREFIX + exception.id),
        overlineContent = { Text(datesText(exception.dateFrom, exception.dateTo, today)) },
        supportingContent = details.takeIf { it.isNotEmpty() }?.let { { Text(it.joinToString(" · ")) } },
    ) {
        Text(stringResource(exception.mode.labelRes()))
    }
}

private const val SOURCE_AGENT = "agent"

internal const val TAG_STAFF_CHIPS = "schedule_staff_chips"
internal const val TAG_SCHEDULE_LIST = "schedule_list"
internal const val TAG_TEMPLATE_EDIT = "schedule_template_edit"
internal const val TAG_EXCEPTION_ADD = "schedule_exception_add"
internal const val TAG_EXCEPTION_PREFIX = "schedule_exception_"
