package ua.nails.feature.schedule

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowLeft
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowRight
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.Person
import androidx.compose.material.icons.filled.Star
import androidx.compose.material.icons.filled.Warning
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.AssistChip
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DatePicker
import androidx.compose.material3.DatePickerDialog
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedCard
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.RadioButton
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TimePicker
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.rememberDatePickerState
import androidx.compose.material3.rememberTimePickerState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.input.KeyboardType
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import java.time.ZoneId
import java.time.ZoneOffset
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.ClientChoice
import ua.nails.core.model.ClientSummary
import ua.nails.core.model.SlotAlternative
import ua.nails.core.model.UaPhone
import ua.nails.core.ui.error.text
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.format.durationText
import ua.nails.core.ui.format.text
import ua.nails.core.ui.navigation.AppointmentFormKey
import ua.nails.core.ui.navigation.AppointmentKey
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

@Composable
fun AppointmentFormRoute(key: AppointmentFormKey) {
    val viewModel = hiltViewModel<AppointmentFormViewModel, AppointmentFormViewModel.Factory>(creationCallback = { it.create(key) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    AppointmentFormScreen(
        state = state,
        effects = viewModel.effects,
        actions = FormActions(
            onClose = { navigator.goBack() },
            onSaved = { id, isNew ->
                navigator.goBack()
                if (isNew) navigator.navigate(AppointmentKey(id))
            },
            onRetry = viewModel::load,
            onClientQueryChange = viewModel::onClientQueryChange,
            onSelectClient = viewModel::selectClient,
            onUseNewClient = viewModel::useNewClient,
            onClearClient = viewModel::clearClient,
            onNewClientPhoneChange = viewModel::onNewClientPhoneChange,
            onSelectStaff = viewModel::selectStaff,
            onSelectService = viewModel::selectService,
            onToggleAddon = viewModel::toggleAddon,
            onSelectDate = viewModel::selectDate,
            onSelectTime = viewModel::selectTime,
            onSelectAlternative = viewModel::selectAlternative,
            onRetrySlots = viewModel::reloadSlots,
            onNoteChange = viewModel::onNoteChange,
            onNotifyChange = viewModel::setNotifyClient,
            onSubmit = viewModel::submit,
            onConfirmOutsideHours = viewModel::confirmOutsideHours,
            onDismissOutsideHours = viewModel::dismissOutsideHours,
        ),
    )
}

/** Everything the form can do; defaults let tests and previews pass only what they need. */
data class FormActions(
    val onClose: () -> Unit = {},
    val onSaved: (String, Boolean) -> Unit = { _, _ -> },
    val onRetry: () -> Unit = {},
    val onClientQueryChange: (String) -> Unit = {},
    val onSelectClient: (ClientSummary) -> Unit = {},
    val onUseNewClient: () -> Unit = {},
    val onClearClient: () -> Unit = {},
    val onNewClientPhoneChange: (String) -> Unit = {},
    val onSelectStaff: (String) -> Unit = {},
    val onSelectService: (String) -> Unit = {},
    val onToggleAddon: (String) -> Unit = {},
    val onSelectDate: (LocalDate) -> Unit = {},
    val onSelectTime: (LocalTime) -> Unit = {},
    val onSelectAlternative: (SlotAlternative) -> Unit = {},
    val onRetrySlots: () -> Unit = {},
    val onNoteChange: (String) -> Unit = {},
    val onNotifyChange: (Boolean) -> Unit = {},
    val onSubmit: () -> Unit = {},
    val onConfirmOutsideHours: () -> Unit = {},
    val onDismissOutsideHours: () -> Unit = {},
)

/** New appointment or reschedule (architecture 10.4): one scrolling form with one main button at the bottom. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun AppointmentFormScreen(
    state: AppointmentFormUiState,
    effects: Flow<FormEffect> = emptyFlow(),
    actions: FormActions = FormActions(),
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is FormEffect.Saved -> actions.onSaved(effect.appointmentId, effect.isNew)
                is FormEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
                is FormEffect.ShowText -> snackbars.showSnackbar(effect.text)
            }
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = actions.onClose) {
                        Icon(Icons.Filled.Close, contentDescription = stringResource(R.string.form_close))
                    }
                },
                title = { Text(stringResource(if (state.isReschedule) R.string.form_title_reschedule else R.string.new_appointment)) },
            )
        },
        bottomBar = {
            Surface(color = MaterialTheme.colorScheme.surfaceContainer) {
                Column {
                    val missing = state.missing
                    if (network.canEdit && missing.isNotEmpty()) {
                        Text(
                            text = stringResource(R.string.form_missing, missing.map { stringResource(it.missingLabel()) }.joinToString(", ")),
                            style = MaterialTheme.typography.bodyMedium,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                            modifier = Modifier
                                .padding(start = NailsTheme.spacing.medium, end = NailsTheme.spacing.medium, top = NailsTheme.spacing.small)
                                .testTag(TAG_MISSING),
                        )
                    }
                    Button(
                        onClick = actions.onSubmit,
                        enabled = network.canEdit && state.canSubmit,
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(NailsTheme.spacing.medium)
                            .testTag(TAG_SUBMIT),
                    ) {
                        if (state.isSaving) {
                            ButtonProgress()
                        } else {
                            Text(stringResource(if (state.isReschedule) R.string.form_submit_reschedule else R.string.form_submit_new))
                        }
                    }
                }
            }
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(
            Modifier
                .padding(padding)
                .fillMaxSize()
                .imePadding(),
        ) {
            val zone = state.zone
            val today = state.today
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = zone ?: ZoneOffset.UTC, today = today ?: LocalDate.MIN)
            when {
                state.isLoading -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                state.loadError != null -> StateMessage(
                    text = state.loadError.text(),
                    actionLabel = stringResource(R.string.today_retry),
                    onAction = actions.onRetry,
                )
                zone != null && today != null -> FormContent(state, zone, today, actions)
            }
        }
    }
    if (state.askOutsideHours) {
        AlertDialog(
            onDismissRequest = actions.onDismissOutsideHours,
            icon = { Icon(Icons.Filled.Warning, contentDescription = null) },
            title = { Text(stringResource(R.string.form_outside_hours_title)) },
            text = { Text(stringResource(R.string.form_outside_hours_text)) },
            confirmButton = {
                TextButton(
                    onClick = actions.onConfirmOutsideHours,
                    enabled = network.canEdit,
                    modifier = Modifier.testTag(TAG_DIALOG_CONFIRM),
                ) { Text(stringResource(R.string.form_outside_hours_confirm)) }
            },
            dismissButton = { TextButton(onClick = actions.onDismissOutsideHours) { Text(stringResource(R.string.dialog_back)) } },
        )
    }
}

@Composable
private fun FormContent(state: AppointmentFormUiState, zone: ZoneId, today: LocalDate, actions: FormActions) {
    val spacing = NailsTheme.spacing
    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(vertical = spacing.small)
            .testTag(TAG_FORM),
    ) {
        Column(Modifier.widthIn(max = spacing.formMaxWidth)) {
            SectionTitle(R.string.form_client)
            ClientSection(state, actions)
            if (state.tenantUi.showsStudioControls && state.tenantUi.staff.size > 1) {
                SectionTitle(R.string.form_master)
                FieldError(state.fieldErrors[FormField.Master])
                StaffFilterRow(state, actions)
            }
            SectionTitle(R.string.form_service)
            ServiceSection(state, actions)
            SectionTitle(R.string.form_date_time)
            DateRow(state.date ?: today, today, actions.onSelectDate)
            TimeSection(state, zone, today, actions)
            if (!state.isReschedule) {
                OutlinedTextField(
                    value = state.note,
                    onValueChange = actions.onNoteChange,
                    label = { Text(stringResource(R.string.form_note)) },
                    isError = state.fieldErrors[FormField.Note] != null,
                    supportingText = state.fieldErrors[FormField.Note]?.let { { Text(it) } },
                    minLines = 2,
                    modifier = Modifier
                        .fillMaxWidth()
                        .padding(horizontal = spacing.medium, vertical = spacing.small)
                        .testTag(TAG_FORM_NOTE),
                )
            }
            NotifyClientRow(
                checked = state.notifyClient,
                onChange = actions.onNotifyChange,
                modifier = Modifier.padding(horizontal = spacing.medium, vertical = spacing.small),
            )
        }
    }
}

@Composable
private fun SectionTitle(text: Int) {
    Text(
        stringResource(text),
        style = MaterialTheme.typography.titleSmall,
        color = MaterialTheme.colorScheme.primary,
        modifier = Modifier.padding(start = NailsTheme.spacing.medium, end = NailsTheme.spacing.medium, top = NailsTheme.spacing.medium),
    )
}

@Composable
private fun FieldError(message: String?) {
    if (message == null) return
    Text(
        message,
        style = MaterialTheme.typography.bodySmall,
        color = MaterialTheme.colorScheme.error,
        modifier = Modifier.padding(horizontal = NailsTheme.spacing.medium),
    )
}

@Composable
private fun ClientSection(state: AppointmentFormUiState, actions: FormActions) {
    val spacing = NailsTheme.spacing
    if (state.isReschedule) {
        ListItem(leadingContent = { Icon(Icons.Filled.Person, contentDescription = null) }) {
            Text(state.original?.clientName ?: stringResource(R.string.today_client_unknown))
        }
        return
    }
    when (val client = state.client) {
        is ClientChoice.Existing -> ListItem(
            leadingContent = { Icon(Icons.Filled.Person, contentDescription = null) },
            supportingContent = client.phone?.let { { Text(UaPhone.display(it)) } },
            trailingContent = { TextButton(onClick = actions.onClearClient) { Text(stringResource(R.string.action_change)) } },
            modifier = Modifier.testTag(TAG_CLIENT_CHOSEN),
        ) { Text(client.name.ifBlank { stringResource(R.string.today_client_unknown) }) }
        is ClientChoice.New -> {
            ListItem(
                leadingContent = { Icon(Icons.Filled.Person, contentDescription = null) },
                overlineContent = { Text(stringResource(R.string.form_new_client)) },
                trailingContent = { TextButton(onClick = actions.onClearClient) { Text(stringResource(R.string.action_change)) } },
                modifier = Modifier.testTag(TAG_CLIENT_CHOSEN),
            ) { Text(client.name) }
            OutlinedTextField(
                value = state.newClientPhone,
                onValueChange = actions.onNewClientPhoneChange,
                label = { Text(stringResource(R.string.form_new_client_phone)) },
                prefix = { Text(UaPhone.COUNTRY_PREFIX) },
                isError = !state.newClientPhoneIsValid || state.fieldErrors[FormField.Phone] != null,
                supportingText = {
                    Text(
                        state.fieldErrors[FormField.Phone]
                            ?: stringResource(if (state.newClientPhoneIsValid) R.string.form_new_client_phone_hint else R.string.form_phone_invalid),
                    )
                },
                singleLine = true,
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Phone),
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(horizontal = spacing.medium)
                    .testTag(TAG_CLIENT_PHONE),
            )
        }
        null -> {
            OutlinedTextField(
                value = state.clientQuery,
                onValueChange = actions.onClientQueryChange,
                label = { Text(stringResource(R.string.form_client_search)) },
                isError = state.fieldErrors[FormField.Client] != null,
                supportingText = state.fieldErrors[FormField.Client]?.let { { Text(it) } },
                singleLine = true,
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(horizontal = spacing.medium)
                    .testTag(TAG_CLIENT_SEARCH),
            )
            if (state.isSearchingClients) LinearProgressIndicator(Modifier.fillMaxWidth().padding(horizontal = spacing.medium))
            state.clientResults.forEach { client ->
                ListItem(
                    supportingContent = listOfNotNull(
                        client.phone?.let(UaPhone::display),
                        if (client.isBlocked) stringResource(R.string.form_client_blocked) else null,
                    ).takeIf { it.isNotEmpty() }?.let { parts -> { Text(parts.joinToString(" · ")) } },
                    modifier = Modifier
                        .clickable { actions.onSelectClient(client) }
                        .testTag(TAG_CLIENT_RESULT_PREFIX + client.id),
                ) { Text(client.displayName.ifBlank { stringResource(R.string.today_client_unknown) }) }
            }
            val name = state.clientQuery.trim()
            if (name.isNotEmpty() && !name.all { it.isDigit() || it == '+' || it.isWhitespace() }) {
                ListItem(
                    leadingContent = { Icon(Icons.Filled.Person, contentDescription = null) },
                    modifier = Modifier
                        .clickable(onClick = actions.onUseNewClient)
                        .testTag(TAG_CLIENT_NEW),
                ) { Text(stringResource(R.string.form_new_client_named, name)) }
            }
        }
    }
}

@Composable
private fun StaffFilterRow(state: AppointmentFormUiState, actions: FormActions) {
    FlowRow(
        modifier = Modifier.padding(horizontal = NailsTheme.spacing.medium),
        horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small),
    ) {
        state.tenantUi.staff.forEach { member ->
            FilterChip(
                selected = state.staffId == member.id,
                onClick = { actions.onSelectStaff(member.id) },
                label = { Text(member.displayName.ifBlank { stringResource(R.string.staff_unnamed) }) },
            )
        }
    }
}

@Composable
private fun ServiceSection(state: AppointmentFormUiState, actions: FormActions) {
    val spacing = NailsTheme.spacing
    FieldError(state.fieldErrors[FormField.Service])
    if (state.bookableServices.isEmpty()) {
        Text(
            stringResource(R.string.form_no_services),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.padding(horizontal = spacing.medium),
        )
        return
    }
    Column(Modifier.selectableGroup()) {
        state.bookableServices.forEach { service ->
            ListItem(
                leadingContent = { RadioButton(selected = service.id == state.serviceId, onClick = null) },
                supportingContent = { Text("${durationText(service.durationMin)} · ${service.price.text(service.priceIsFrom)}") },
                modifier = Modifier
                    .selectable(selected = service.id == state.serviceId, role = Role.RadioButton, onClick = { actions.onSelectService(service.id) })
                    .testTag(TAG_SERVICE_PREFIX + service.id),
            ) { Text(service.name) }
        }
    }
    if (state.addons.isNotEmpty()) {
        Text(
            stringResource(R.string.form_addons),
            style = MaterialTheme.typography.labelLarge,
            modifier = Modifier.padding(horizontal = spacing.medium),
        )
        FlowRow(
            modifier = Modifier.padding(horizontal = spacing.medium),
            horizontalArrangement = Arrangement.spacedBy(spacing.small),
        ) {
            state.addons.forEach { addon ->
                FilterChip(
                    selected = addon.id in state.addonIds,
                    onClick = { actions.onToggleAddon(addon.id) },
                    label = { Text("${addon.name} · ${addon.price.text(addon.priceIsFrom)}") },
                    modifier = Modifier.testTag(TAG_ADDON_PREFIX + addon.id),
                )
            }
        }
    }
    (state.slots as? SlotsState.Loaded)?.offer?.let { offer ->
        Text(
            stringResource(R.string.form_offer, durationText(offer.durationMin), offer.price.text()),
            style = MaterialTheme.typography.bodyMedium,
            modifier = Modifier
                .padding(horizontal = spacing.medium, vertical = spacing.small)
                .testTag(TAG_OFFER),
        )
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun DateRow(date: LocalDate, today: LocalDate, onSelect: (LocalDate) -> Unit) {
    var picking by rememberSaveable { mutableStateOf(false) }
    Row(
        verticalAlignment = Alignment.CenterVertically,
        modifier = Modifier.padding(horizontal = NailsTheme.spacing.small),
    ) {
        IconButton(onClick = { onSelect(date.minusDays(1)) }) {
            Icon(Icons.AutoMirrored.Filled.KeyboardArrowLeft, contentDescription = stringResource(R.string.form_previous_day))
        }
        OutlinedButton(onClick = { picking = true }, modifier = Modifier.weight(1f).testTag(TAG_DATE)) {
            Text(UkFormats.weekdayDayMonth(date, today))
        }
        IconButton(onClick = { onSelect(date.plusDays(1)) }) {
            Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = stringResource(R.string.form_next_day))
        }
    }
    if (picking) {
        // DatePicker works in UTC milliseconds of the date's midnight.
        val pickerState = rememberDatePickerState(initialSelectedDateMillis = date.atStartOfDay(ZoneOffset.UTC).toInstant().toEpochMilli())
        DatePickerDialog(
            onDismissRequest = { picking = false },
            confirmButton = {
                TextButton(onClick = {
                    picking = false
                    pickerState.selectedDateMillis?.let { onSelect(Instant.ofEpochMilli(it).atZone(ZoneOffset.UTC).toLocalDate()) }
                }) { Text(stringResource(R.string.dialog_ok)) }
            },
            dismissButton = { TextButton(onClick = { picking = false }) { Text(stringResource(R.string.dialog_back)) } },
        ) { DatePicker(state = pickerState) }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun TimeSection(state: AppointmentFormUiState, zone: ZoneId, today: LocalDate, actions: FormActions) {
    val spacing = NailsTheme.spacing
    var pickingTime by rememberSaveable { mutableStateOf(false) }
    FieldError(state.fieldErrors[FormField.Time])
    state.alternatives?.let { alternatives -> AlternativesCard(alternatives, zone, today, actions.onSelectAlternative) }
    when (val slots = state.slots) {
        SlotsState.Idle -> Text(
            stringResource(R.string.form_slots_choose_service),
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.padding(horizontal = spacing.medium),
        )
        SlotsState.Loading -> LinearProgressIndicator(
            Modifier
                .fillMaxWidth()
                .padding(spacing.medium),
        )
        is SlotsState.Failed -> Column(Modifier.padding(horizontal = spacing.medium)) {
            Text(slots.message ?: slots.error?.text().orEmpty(), color = MaterialTheme.colorScheme.error)
            TextButton(onClick = actions.onRetrySlots) { Text(stringResource(R.string.today_retry)) }
        }
        is SlotsState.Loaded -> if (state.visibleSlots.isEmpty()) {
            Text(
                stringResource(R.string.form_slots_empty),
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.padding(horizontal = spacing.medium),
            )
        } else {
            Text(
                stringResource(R.string.form_slots_hint),
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.padding(horizontal = spacing.medium),
            )
        }
    }
    FlowRow(
        modifier = Modifier
            .padding(horizontal = spacing.medium)
            .testTag(TAG_SLOTS),
        horizontalArrangement = Arrangement.spacedBy(spacing.small),
    ) {
        state.visibleSlots.forEach { slot ->
            val time = slot.start.atZoneSameInstant(zone).toLocalTime()
            val label = UkFormats.time(slot.start, zone)
            FilterChip(
                selected = state.time == time,
                onClick = { actions.onSelectTime(time) },
                label = { Text(label) },
                leadingIcon = if (slot.recommended) {
                    { Icon(Icons.Filled.Star, contentDescription = stringResource(R.string.form_slot_recommended)) }
                } else {
                    null
                },
                modifier = Modifier.testTag(TAG_SLOT_PREFIX + label),
            )
        }
        AssistChip(
            onClick = { pickingTime = true },
            label = { Text(stringResource(R.string.form_other_time)) },
            modifier = Modifier.testTag(TAG_OTHER_TIME),
        )
    }
    val chosen = state.time
    if (chosen != null) {
        Text(
            stringResource(R.string.form_chosen_time, chosen.toString()),
            style = MaterialTheme.typography.bodyLarge,
            modifier = Modifier.padding(horizontal = spacing.medium, vertical = spacing.extraSmall),
        )
    }
    if (state.isTimeOutsideWindows) {
        Row(
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(spacing.small),
            modifier = Modifier
                .padding(horizontal = spacing.medium)
                .testTag(TAG_OFF_GRID_WARNING),
        ) {
            Icon(Icons.Filled.Warning, contentDescription = null, tint = MaterialTheme.colorScheme.tertiary)
            Text(stringResource(R.string.form_time_outside_windows), style = MaterialTheme.typography.bodyMedium)
        }
    }
    if (pickingTime) {
        val initial = chosen ?: LocalTime.of(DEFAULT_HOUR, 0)
        val pickerState = rememberTimePickerState(initialHour = initial.hour, initialMinute = initial.minute, is24Hour = true)
        AlertDialog(
            onDismissRequest = { pickingTime = false },
            title = { Text(stringResource(R.string.form_other_time)) },
            text = { TimePicker(state = pickerState) },
            confirmButton = {
                TextButton(onClick = {
                    pickingTime = false
                    actions.onSelectTime(LocalTime.of(pickerState.hour, pickerState.minute))
                }) { Text(stringResource(R.string.dialog_ok)) }
            },
            dismissButton = { TextButton(onClick = { pickingTime = false }) { Text(stringResource(R.string.dialog_back)) } },
        )
    }
}

/** 409 `slot_taken`: the chosen time was just taken; the server's nearest free windows. */
@Composable
private fun AlternativesCard(alternatives: List<SlotAlternative>, zone: ZoneId, today: LocalDate, onSelect: (SlotAlternative) -> Unit) {
    val spacing = NailsTheme.spacing
    OutlinedCard(
        modifier = Modifier
            .fillMaxWidth()
            .padding(spacing.medium)
            .testTag(TAG_ALTERNATIVES),
    ) {
        Column(Modifier.padding(spacing.medium), verticalArrangement = Arrangement.spacedBy(spacing.small)) {
            Text(stringResource(R.string.form_slot_taken), style = MaterialTheme.typography.titleSmall, color = MaterialTheme.colorScheme.error)
            if (alternatives.isEmpty()) {
                Text(stringResource(R.string.form_slot_taken_no_alternatives))
            } else {
                Text(stringResource(R.string.form_slot_taken_alternatives))
                FlowRow(horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
                    alternatives.forEach { alternative ->
                        val start = alternative.start.atZoneSameInstant(zone)
                        val label = if (start.toLocalDate() == today) {
                            UkFormats.time(start)
                        } else {
                            "${UkFormats.dayMonth(start.toLocalDate(), today)}, ${UkFormats.time(start)}"
                        }
                        AssistChip(
                            onClick = { onSelect(alternative) },
                            label = { Text(label) },
                            modifier = Modifier.testTag(TAG_ALTERNATIVE_PREFIX + UkFormats.time(start)),
                        )
                    }
                }
            }
        }
    }
    HorizontalDivider()
}

/** How the hint under the disabled button names a missing part. */
private fun FormField.missingLabel(): Int = when (this) {
    FormField.Client -> R.string.form_missing_client
    FormField.Service -> R.string.form_missing_service
    else -> R.string.form_missing_time
}

private const val DEFAULT_HOUR = 10

internal const val TAG_FORM = "form"
internal const val TAG_SUBMIT = "form_submit"
internal const val TAG_MISSING = "form_missing"
internal const val TAG_CLIENT_SEARCH = "form_client_search"
internal const val TAG_CLIENT_RESULT_PREFIX = "form_client_"
internal const val TAG_CLIENT_NEW = "form_client_new"
internal const val TAG_CLIENT_CHOSEN = "form_client_chosen"
internal const val TAG_CLIENT_PHONE = "form_client_phone"
internal const val TAG_SERVICE_PREFIX = "form_service_"
internal const val TAG_ADDON_PREFIX = "form_addon_"
internal const val TAG_OFFER = "form_offer"
internal const val TAG_DATE = "form_date"
internal const val TAG_SLOTS = "form_slots"
internal const val TAG_SLOT_PREFIX = "form_slot_"
internal const val TAG_OTHER_TIME = "form_other_time"
internal const val TAG_OFF_GRID_WARNING = "form_off_grid"
internal const val TAG_ALTERNATIVES = "form_alternatives"
internal const val TAG_ALTERNATIVE_PREFIX = "form_alternative_"
internal const val TAG_FORM_NOTE = "form_note"
