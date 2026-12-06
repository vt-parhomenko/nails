package ua.nails.feature.services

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
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.ArrowDropDown
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material.icons.filled.Search
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.InputChip
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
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
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.CatalogItem
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.ui.error.UserError
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.FormSectionTitle
import ua.nails.core.ui.form.NumberField
import ua.nails.core.ui.form.RadioRow
import ua.nails.core.ui.form.SwitchRow
import ua.nails.core.ui.format.durationText
import ua.nails.core.ui.format.text
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

@Composable
fun ServiceFormRoute(key: ServiceFormKey) {
    val viewModel = hiltViewModel<ServiceFormViewModel, ServiceFormViewModel.Factory>(creationCallback = { it.create(key) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    ServiceFormScreen(
        state = state,
        effects = viewModel.effects,
        actions = ServiceFormActions(
            onClose = { navigator.goBack() },
            onDone = { navigator.goBack() },
            onRetry = viewModel::load,
            onQuery = viewModel::onQuery,
            onCatalogItem = viewModel::chooseCatalogItem,
            onOwn = viewModel::chooseOwn,
            onChangeChoice = viewModel::changeChoice,
            onEdit = viewModel::edit,
            onKind = viewModel::setKind,
            onComboItem = viewModel::toggleComboItem,
            onComboSum = viewModel::useComboSum,
            onAddon = viewModel::toggleAddon,
            onParent = viewModel::toggleParent,
            onAliasInput = viewModel::onAliasInput,
            onAddAlias = viewModel::addAlias,
            onRemoveAlias = viewModel::removeAlias,
            onStaff = viewModel::setStaff,
            onSave = viewModel::save,
            onDelete = viewModel::delete,
        ),
    )
}

/** Callbacks of the service form. */
class ServiceFormActions(
    val onClose: () -> Unit = {},
    val onDone: () -> Unit = {},
    val onRetry: () -> Unit = {},
    val onQuery: (String) -> Unit = {},
    val onCatalogItem: (CatalogItem) -> Unit = {},
    val onOwn: () -> Unit = {},
    val onChangeChoice: () -> Unit = {},
    val onEdit: ((ServiceDraft) -> ServiceDraft) -> Unit = {},
    val onKind: (ServiceKind) -> Unit = {},
    val onComboItem: (String) -> Unit = {},
    val onComboSum: () -> Unit = {},
    val onAddon: (String) -> Unit = {},
    val onParent: (String) -> Unit = {},
    val onAliasInput: (String) -> Unit = {},
    val onAddAlias: () -> Unit = {},
    val onRemoveAlias: (String) -> Unit = {},
    val onStaff: (String, (StaffDraft) -> StaffDraft) -> Unit = { _, _ -> },
    val onSave: () -> Unit = {},
    val onDelete: () -> Unit = {},
)

/**
 * A service (architecture 10.4): a new one starts with the catalog search or «Своя послуга»; then one form with
 * «Зберегти» at the bottom. Read-only for a studio master; saving needs the server.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ServiceFormScreen(
    state: ServiceFormUiState,
    effects: Flow<ServiceFormEffect> = emptyFlow(),
    actions: ServiceFormActions = ServiceFormActions(),
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val spacing = NailsTheme.spacing
    var confirmDelete by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                ServiceFormEffect.Done -> actions.onDone()
                is ServiceFormEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
                is ServiceFormEffect.ShowText -> snackbars.showSnackbar(effect.text)
                is ServiceFormEffect.ShowMessage -> snackbars.showSnackbar(resources.getString(effect.message, effect.arg))
            }
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = actions.onClose) { Icon(Icons.Filled.Close, contentDescription = stringResource(R.string.form_close)) }
                },
                title = { Text(state.base?.name?.takeIf { !state.isNew } ?: stringResource(if (state.isNew) R.string.service_new_title else R.string.service_edit_title)) },
                actions = {
                    if (state.base != null && state.isOwner) {
                        IconButton(
                            onClick = { confirmDelete = true },
                            enabled = network.canEdit && state.isEditable,
                            modifier = Modifier.testTag(TAG_SERVICE_DELETE),
                        ) {
                            if (state.isDeleting) ButtonProgress() else Icon(Icons.Filled.Delete, contentDescription = stringResource(R.string.action_delete))
                        }
                    }
                },
            )
        },
        bottomBar = {
            if (state.isOwner && !state.choosing && !state.isLoading && state.loadError == null) {
                Surface(color = MaterialTheme.colorScheme.surfaceContainer) {
                    Button(
                        onClick = actions.onSave,
                        enabled = network.canEdit && state.canSave,
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(spacing.medium)
                            .testTag(TAG_SERVICE_SAVE),
                    ) {
                        if (state.isSaving) ButtonProgress() else Text(stringResource(R.string.action_save))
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
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = ZoneId.systemDefault(), today = LocalDate.now())
            when {
                state.loadError != null -> StateMessage(
                    text = if (state.loadError == UserError.NotFound) stringResource(R.string.service_not_found) else state.loadError.text(),
                    actionLabel = stringResource(R.string.retry),
                    onAction = actions.onRetry,
                )
                state.isLoading -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                state.choosing -> CatalogChoice(state, actions)
                else -> ServiceDetails(state, actions)
            }
        }
    }
    if (confirmDelete) {
        AlertDialog(
            onDismissRequest = { confirmDelete = false },
            title = { Text(stringResource(R.string.service_delete_title)) },
            text = { Text(stringResource(R.string.service_delete_text)) },
            confirmButton = {
                TextButton(
                    onClick = {
                        confirmDelete = false
                        actions.onDelete()
                    },
                    modifier = Modifier.testTag(TAG_SERVICE_DELETE_CONFIRM),
                ) { Text(stringResource(R.string.action_delete)) }
            },
            dismissButton = { TextButton(onClick = { confirmDelete = false }) { Text(stringResource(R.string.action_cancel)) } },
        )
    }
}

/** The first step of a new service: the catalog search, its matches by category, and «Своя послуга». */
@Composable
private fun CatalogChoice(state: ServiceFormUiState, actions: ServiceFormActions) {
    val spacing = NailsTheme.spacing
    Column(Modifier.fillMaxSize()) {
        OutlinedTextField(
            value = state.query,
            onValueChange = actions.onQuery,
            label = { Text(stringResource(R.string.service_search)) },
            leadingIcon = { Icon(Icons.Filled.Search, contentDescription = null) },
            singleLine = true,
            modifier = Modifier
                .fillMaxWidth()
                .padding(horizontal = spacing.medium, vertical = spacing.small)
                .testTag(TAG_CATALOG_SEARCH),
        )
        FormHint(stringResource(R.string.service_choose_hint), Modifier.padding(horizontal = spacing.medium))
        val matches = state.catalogMatches
        LazyColumn(Modifier.fillMaxSize().testTag(TAG_CATALOG_LIST)) {
            item {
                ListItem(
                    modifier = Modifier
                        .clickable(onClick = actions.onOwn)
                        .testTag(TAG_CATALOG_OWN),
                    leadingContent = { Icon(Icons.Filled.Add, contentDescription = null) },
                    supportingContent = { Text(stringResource(R.string.service_own_hint)) },
                ) { Text(stringResource(R.string.service_own)) }
                HorizontalDivider()
            }
            if (matches.isEmpty()) {
                item { FormHint(stringResource(R.string.service_catalog_empty), Modifier.padding(spacing.medium)) }
            }
            matches.forEach { (category, items) ->
                item(key = "category_${category.id}") {
                    Text(
                        category.name,
                        style = MaterialTheme.typography.titleSmall,
                        color = MaterialTheme.colorScheme.primary,
                        modifier = Modifier.padding(start = spacing.medium, end = spacing.medium, top = spacing.medium),
                    )
                }
                items(items, key = { it.id }) { item ->
                    ListItem(
                        modifier = Modifier
                            .clickable { actions.onCatalogItem(item) }
                            .testTag(TAG_CATALOG_ITEM_PREFIX + item.code),
                        supportingContent = item.synonyms.takeIf { it.isNotEmpty() }?.let { synonyms -> { Text(synonyms.take(SYNONYMS_SHOWN).joinToString(", ")) } },
                    ) { Text(item.name) }
                }
            }
        }
    }
}

@Composable
private fun ServiceDetails(state: ServiceFormUiState, actions: ServiceFormActions) {
    val spacing = NailsTheme.spacing
    val draft = state.draft
    val enabled = state.isEditable
    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(spacing.medium)
            .widthIn(max = spacing.formMaxWidth)
            .testTag(TAG_SERVICE_FORM),
        verticalArrangement = Arrangement.spacedBy(spacing.small),
    ) {
        if (!state.isOwner) FormHint(stringResource(R.string.services_owner_only))
        Origin(state, actions)
        OutlinedTextField(
            value = draft.name,
            onValueChange = { v -> if (v.length <= ServiceDraft.NAME_MAX) actions.onEdit { it.copy(name = v) } },
            label = { Text(stringResource(R.string.service_name)) },
            isError = state.fieldErrors[ServiceField.Name] != null,
            supportingText = { Text(state.fieldErrors[ServiceField.Name] ?: stringResource(R.string.service_name_hint)) },
            singleLine = true,
            enabled = enabled,
            keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Sentences),
            modifier = Modifier
                .fillMaxWidth()
                .testTag(TAG_SERVICE_NAME),
        )
        KindChoice(state, actions)
        Row(horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
            NumberField(
                value = draft.duration,
                onValueChange = { v -> actions.onEdit { it.copy(duration = v) } },
                label = stringResource(R.string.service_duration),
                suffix = stringResource(R.string.minutes_suffix),
                hint = draft.durationMin?.takeIf { it > 0 }?.let { durationText(it) },
                error = state.fieldErrors[ServiceField.Duration]
                    ?: if (draft.duration.isNotEmpty() && draft.durationMin == null) stringResource(R.string.error_duration, draft.minDuration, DURATION_MAX) else null,
                enabled = enabled,
                maxDigits = 3,
                modifier = Modifier
                    .weight(1f)
                    .testTag(TAG_SERVICE_DURATION),
            )
            NumberField(
                value = draft.price,
                onValueChange = { v -> actions.onEdit { it.copy(price = v) } },
                label = stringResource(R.string.service_price),
                suffix = stringResource(R.string.uah_suffix),
                error = state.fieldErrors[ServiceField.Price]
                    ?: if (draft.price.isNotEmpty() && draft.priceMinor == null) stringResource(R.string.error_price) else null,
                enabled = enabled,
                decimal = true,
                maxDigits = 9,
                modifier = Modifier
                    .weight(1f)
                    .testTag(TAG_SERVICE_PRICE),
            )
        }
        SwitchRow(
            title = stringResource(R.string.service_price_from),
            subtitle = stringResource(R.string.service_price_from_hint),
            checked = draft.priceIsFrom,
            onCheckedChange = { on -> actions.onEdit { it.copy(priceIsFrom = on) } },
            enabled = enabled,
        )
        NumberField(
            value = draft.bufferAfter,
            onValueChange = { v -> actions.onEdit { it.copy(bufferAfter = v) } },
            label = stringResource(R.string.service_buffer_after),
            suffix = stringResource(R.string.minutes_suffix),
            placeholder = stringResource(R.string.service_buffer_after_rules),
            hint = stringResource(R.string.service_buffer_after_hint),
            error = state.fieldErrors[ServiceField.BufferAfter]
                ?: if (!draft.bufferAfterIsValid) stringResource(R.string.error_buffer, BUFFER_MAX) else null,
            enabled = enabled,
            maxDigits = 3,
            modifier = Modifier.testTag(TAG_SERVICE_BUFFER_AFTER),
        )
        when (draft.kind) {
            ServiceKind.Combo -> {
                ComboItems(state, actions)
                Addons(state, actions)
            }
            ServiceKind.Main -> Addons(state, actions)
            ServiceKind.Addon -> Parents(state, actions)
        }
        SwitchRow(
            title = stringResource(R.string.service_online),
            subtitle = stringResource(R.string.service_online_hint),
            checked = draft.isBookableOnline,
            onCheckedChange = { on -> actions.onEdit { it.copy(isBookableOnline = on) } },
            enabled = enabled,
            modifier = Modifier.testTag(TAG_SERVICE_ONLINE),
        )
        SwitchRow(
            title = stringResource(R.string.service_active),
            subtitle = stringResource(R.string.service_active_hint),
            checked = draft.isActive,
            onCheckedChange = { on -> actions.onEdit { it.copy(isActive = on) } },
            enabled = enabled,
            modifier = Modifier.testTag(TAG_SERVICE_ACTIVE),
        )
        OutlinedTextField(
            value = draft.description,
            onValueChange = { v -> if (v.length <= ServiceDraft.DESCRIPTION_MAX) actions.onEdit { it.copy(description = v) } },
            label = { Text(stringResource(R.string.service_description)) },
            isError = state.fieldErrors[ServiceField.Description] != null,
            supportingText = { Text(state.fieldErrors[ServiceField.Description] ?: stringResource(R.string.service_description_hint)) },
            minLines = 2,
            enabled = enabled,
            modifier = Modifier.fillMaxWidth(),
        )
        Aliases(state, actions)
        if (state.staff.isNotEmpty()) StaffOverrides(state, actions)
    }
}

/** «З довідника: …» with «Змінити» for a new service, or the category of an own one. */
@Composable
private fun Origin(state: ServiceFormUiState, actions: ServiceFormActions) {
    val draft = state.draft
    val enabled = state.isEditable
    if (draft.catalogServiceId != null) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text(
                    stringResource(R.string.service_from_catalog, state.catalogItem?.name ?: draft.name),
                    style = MaterialTheme.typography.bodyMedium,
                    modifier = Modifier.testTag(TAG_SERVICE_ORIGIN),
                )
                state.categoryName?.let { FormHint(it) }
            }
            if (state.base == null) TextButton(onClick = actions.onChangeChoice, enabled = enabled) { Text(stringResource(R.string.service_change_choice)) }
        }
        return
    }
    if (state.base == null) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text(stringResource(R.string.service_own), style = MaterialTheme.typography.bodyMedium, modifier = Modifier.weight(1f).testTag(TAG_SERVICE_ORIGIN))
            TextButton(onClick = actions.onChangeChoice, enabled = enabled) { Text(stringResource(R.string.service_change_choice)) }
        }
    }
    var open by rememberSaveable { mutableStateOf(false) }
    Column {
        Text(stringResource(R.string.service_category), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        Box {
            OutlinedButton(onClick = { open = true }, enabled = enabled, modifier = Modifier.testTag(TAG_SERVICE_CATEGORY)) {
                Text(state.categoryName ?: stringResource(R.string.service_category_none))
                Icon(Icons.Filled.ArrowDropDown, contentDescription = null)
            }
            DropdownMenu(expanded = open, onDismissRequest = { open = false }) {
                DropdownMenuItem(text = { Text(stringResource(R.string.service_category_none)) }, onClick = {
                    open = false
                    actions.onEdit { it.copy(categoryId = null) }
                })
                state.catalog.forEach { category ->
                    DropdownMenuItem(text = { Text(category.name) }, onClick = {
                        open = false
                        actions.onEdit { it.copy(categoryId = category.id) }
                    }, modifier = Modifier.testTag(TAG_CATEGORY_PREFIX + category.code))
                }
            }
        }
        state.fieldErrors[ServiceField.Category]?.let { ErrorText(it) }
    }
}

/** The kind: chosen for a new service, shown for an existing one (it never changes, architecture 7.16). */
@Composable
private fun KindChoice(state: ServiceFormUiState, actions: ServiceFormActions) {
    val kind = state.draft.kind
    if (state.base != null) {
        FormHint(stringResource(R.string.service_kind_fixed, stringResource(kind.labelRes())))
        return
    }
    FormSectionTitle(stringResource(R.string.service_kind))
    Column(Modifier.selectableGroup()) {
        ServiceKind.entries.forEach { option ->
            RadioRow(
                title = stringResource(option.labelRes()),
                subtitle = stringResource(option.hintRes()),
                selected = option == kind,
                onSelect = { actions.onKind(option) },
                enabled = state.isEditable,
                modifier = Modifier.testTag(TAG_KIND_PREFIX + option.name),
            )
        }
    }
    state.fieldErrors[ServiceField.Kind]?.let { ErrorText(it) }
}

@Composable
private fun ComboItems(state: ServiceFormUiState, actions: ServiceFormActions) {
    FormSectionTitle(stringResource(R.string.service_combo_items))
    FormHint(stringResource(R.string.service_combo_items_hint))
    ServiceChips(state.comboCandidates, state.draft.comboItemIds.toSet(), state.isEditable, TAG_COMBO_ITEM_PREFIX, actions.onComboItem)
    val error = state.fieldErrors[ServiceField.ComboItems]
        ?: if (state.draft.comboItemIds.size < ServiceDraft.MIN_COMBO_ITEMS) stringResource(R.string.error_combo_items) else null
    error?.let { ErrorText(it) }
    state.comboSum?.let { (minutes, price) ->
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text(
                stringResource(R.string.service_combo_sum, durationText(minutes), price.text()),
                style = MaterialTheme.typography.bodyMedium,
                modifier = Modifier.weight(1f),
            )
            TextButton(onClick = actions.onComboSum, enabled = state.isEditable, modifier = Modifier.testTag(TAG_COMBO_SUM)) {
                Text(stringResource(R.string.service_combo_use_sum))
            }
        }
    }
}

@Composable
private fun Addons(state: ServiceFormUiState, actions: ServiceFormActions) {
    FormSectionTitle(stringResource(R.string.service_addons))
    FormHint(stringResource(R.string.service_addons_hint))
    if (state.addonCandidates.isEmpty()) {
        Text(stringResource(R.string.service_addons_none), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
    ServiceChips(state.addonCandidates, state.draft.addonIds.toSet(), state.isEditable, TAG_ADDON_PREFIX, actions.onAddon)
    state.fieldErrors[ServiceField.Addons]?.let { ErrorText(it) }
}

@Composable
private fun Parents(state: ServiceFormUiState, actions: ServiceFormActions) {
    FormSectionTitle(stringResource(R.string.service_parents))
    if (state.parentCandidates.isEmpty()) {
        Text(stringResource(R.string.service_parents_none), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
    }
    ServiceChips(state.parentCandidates, state.draft.parentIds, state.isEditable, TAG_PARENT_PREFIX, actions.onParent)
    state.fieldErrors[ServiceField.Addons]?.let { ErrorText(it) }
}

@Composable
private fun ServiceChips(services: List<Service>, selected: Set<String>, enabled: Boolean, tagPrefix: String, onToggle: (String) -> Unit) {
    FlowRow(horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small)) {
        services.forEach { service ->
            FilterChip(
                selected = service.id in selected,
                onClick = { onToggle(service.id) },
                label = { Text(service.name) },
                enabled = enabled,
                modifier = Modifier.testTag(tagPrefix + service.id),
            )
        }
    }
}

@Composable
private fun Aliases(state: ServiceFormUiState, actions: ServiceFormActions) {
    val spacing = NailsTheme.spacing
    FormSectionTitle(stringResource(R.string.service_aliases))
    FormHint(stringResource(R.string.service_aliases_hint))
    FlowRow(horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
        state.draft.aliases.forEach { alias ->
            InputChip(
                selected = false,
                onClick = { actions.onRemoveAlias(alias) },
                label = { Text(alias) },
                enabled = state.isEditable,
                trailingIcon = { Icon(Icons.Filled.Close, contentDescription = stringResource(R.string.service_alias_remove, alias)) },
                modifier = Modifier.testTag(TAG_ALIAS_PREFIX + alias),
            )
        }
    }
    if (state.isOwner && state.draft.aliases.size < ServiceDraft.ALIASES_MAX) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
            OutlinedTextField(
                value = state.aliasInput,
                onValueChange = actions.onAliasInput,
                label = { Text(stringResource(R.string.service_alias_new)) },
                singleLine = true,
                enabled = state.isEditable,
                keyboardOptions = KeyboardOptions(imeAction = ImeAction.Done),
                keyboardActions = KeyboardActions(onDone = { actions.onAddAlias() }),
                modifier = Modifier
                    .weight(1f)
                    .testTag(TAG_ALIAS_INPUT),
            )
            TextButton(onClick = actions.onAddAlias, enabled = state.isEditable && state.aliasInput.isNotBlank(), modifier = Modifier.testTag(TAG_ALIAS_ADD)) {
                Text(stringResource(R.string.service_alias_add))
            }
        }
    }
    state.fieldErrors[ServiceField.Aliases]?.let { ErrorText(it) }
}

/** Studio owner: who does the service and, if different, at what price and duration (architecture 10.4, 10.8). */
@Composable
private fun StaffOverrides(state: ServiceFormUiState, actions: ServiceFormActions) {
    val spacing = NailsTheme.spacing
    FormSectionTitle(stringResource(R.string.service_staff))
    FormHint(stringResource(R.string.service_staff_hint))
    state.staff.forEach { member ->
        val draft = state.draft.staff[member.id] ?: StaffDraft()
        Column(Modifier.testTag(TAG_STAFF_PREFIX + member.id)) {
            SwitchRow(
                title = member.displayName,
                checked = draft.enabled,
                onCheckedChange = { on -> actions.onStaff(member.id) { it.copy(enabled = on) } },
                enabled = state.isEditable,
            )
            if (draft.enabled) {
                Row(horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
                    NumberField(
                        value = draft.price,
                        onValueChange = { v -> actions.onStaff(member.id) { it.copy(price = v) } },
                        label = stringResource(R.string.service_price),
                        suffix = stringResource(R.string.uah_suffix),
                        hint = stringResource(R.string.service_staff_same),
                        error = if (draft.price.isNotBlank() && draft.toSetting("") == null) stringResource(R.string.error_price) else null,
                        enabled = state.isEditable,
                        decimal = true,
                        maxDigits = 9,
                        modifier = Modifier.weight(1f),
                    )
                    NumberField(
                        value = draft.duration,
                        onValueChange = { v -> actions.onStaff(member.id) { it.copy(duration = v) } },
                        label = stringResource(R.string.service_duration),
                        suffix = stringResource(R.string.minutes_suffix),
                        hint = stringResource(R.string.service_staff_same),
                        enabled = state.isEditable,
                        maxDigits = 3,
                        modifier = Modifier
                            .weight(1f)
                            .testTag(TAG_STAFF_DURATION_PREFIX + member.id),
                    )
                }
            }
        }
    }
    state.fieldErrors[ServiceField.Staff]?.let { ErrorText(it) }
}

@Composable
private fun ErrorText(text: String) {
    Text(text, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.error)
}

private fun ServiceKind.labelRes(): Int = when (this) {
    ServiceKind.Main -> R.string.service_kind_main
    ServiceKind.Addon -> R.string.service_kind_addon
    ServiceKind.Combo -> R.string.service_kind_combo
}

private fun ServiceKind.hintRes(): Int = when (this) {
    ServiceKind.Main -> R.string.service_kind_main_hint
    ServiceKind.Addon -> R.string.service_kind_addon_hint
    ServiceKind.Combo -> R.string.service_kind_combo_hint
}

private const val SYNONYMS_SHOWN = 4

internal const val TAG_CATALOG_SEARCH = "service_catalog_search"
internal const val TAG_CATALOG_LIST = "service_catalog_list"
internal const val TAG_CATALOG_OWN = "service_catalog_own"
internal const val TAG_CATALOG_ITEM_PREFIX = "service_catalog_item_"
internal const val TAG_SERVICE_FORM = "service_form"
internal const val TAG_SERVICE_ORIGIN = "service_origin"
internal const val TAG_SERVICE_NAME = "service_name"
internal const val TAG_SERVICE_DURATION = "service_duration"
internal const val TAG_SERVICE_PRICE = "service_price"
internal const val TAG_SERVICE_BUFFER_AFTER = "service_buffer_after"
internal const val TAG_SERVICE_ONLINE = "service_online"
internal const val TAG_SERVICE_ACTIVE = "service_active"
internal const val TAG_SERVICE_CATEGORY = "service_category"
internal const val TAG_CATEGORY_PREFIX = "service_category_"
internal const val TAG_SERVICE_SAVE = "service_save"
internal const val TAG_SERVICE_DELETE = "service_delete"
internal const val TAG_SERVICE_DELETE_CONFIRM = "service_delete_confirm"
internal const val TAG_KIND_PREFIX = "service_kind_"
internal const val TAG_COMBO_ITEM_PREFIX = "service_combo_item_"
internal const val TAG_COMBO_SUM = "service_combo_sum"
internal const val TAG_ADDON_PREFIX = "service_addon_"
internal const val TAG_PARENT_PREFIX = "service_parent_"
internal const val TAG_ALIAS_PREFIX = "service_alias_"
internal const val TAG_ALIAS_INPUT = "service_alias_input"
internal const val TAG_ALIAS_ADD = "service_alias_add"
internal const val TAG_STAFF_PREFIX = "service_staff_"
internal const val TAG_STAFF_DURATION_PREFIX = "service_staff_duration_"
