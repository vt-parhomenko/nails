package ua.nails.feature.services

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.MoreVert
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExtendedFloatingActionButton
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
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
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.Service
import ua.nails.core.model.ServiceKind
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.format.durationText
import ua.nails.core.ui.format.text
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

@Composable
fun ServicesRoute(viewModel: ServicesViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { }
    }
    ServicesScreen(
        state = state,
        effects = viewModel.effects,
        actions = ServicesActions(
            onBack = { navigator.goBack() },
            onRetry = viewModel::reload,
            onOpen = { navigator.navigate(ServiceFormKey(it)) },
            onMoveUp = viewModel::moveUp,
            onMoveDown = viewModel::moveDown,
            onActive = viewModel::setActive,
            onOnline = viewModel::setOnline,
        ),
    )
}

/** Callbacks of «Послуги». */
class ServicesActions(
    val onBack: () -> Unit = {},
    val onRetry: () -> Unit = {},
    /** Null — a new service. */
    val onOpen: (String?) -> Unit = {},
    val onMoveUp: (String) -> Unit = {},
    val onMoveDown: (String) -> Unit = {},
    val onActive: (String, Boolean) -> Unit = { _, _ -> },
    val onOnline: (String, Boolean) -> Unit = { _, _ -> },
)

/**
 * «Послуги» (architecture 10.4): by catalog category, each with its duration, price, kind and flags; the owner's menu
 * moves a service and turns it or its online booking on and off. FAB «Нова послуга» (owner, online).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ServicesScreen(
    state: ServicesUiState,
    effects: Flow<ServicesEffect> = emptyFlow(),
    actions: ServicesActions = ServicesActions(),
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val spacing = NailsTheme.spacing
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is ServicesEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
            }
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = actions.onBack) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back)) }
                },
                title = { Text(stringResource(R.string.services_title)) },
            )
        },
        floatingActionButton = {
            // A FAB has no disabled state in Material 3: offline it is hidden (AGENTS.md).
            if (state.isOwner && network.canEdit && state.loaded) {
                ExtendedFloatingActionButton(
                    onClick = { actions.onOpen(null) },
                    icon = { Icon(Icons.Filled.Add, contentDescription = null) },
                    text = { Text(stringResource(R.string.services_new)) },
                    modifier = Modifier.testTag(TAG_SERVICE_NEW),
                )
            }
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(
            Modifier
                .padding(padding)
                .fillMaxSize(),
        ) {
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = ZoneId.systemDefault(), today = LocalDate.now())
            if ((state.isLoading || state.isBusy) && state.loaded) LinearProgressIndicator(Modifier.fillMaxWidth())
            when {
                state.loadError != null && !state.loaded ->
                    StateMessage(state.loadError.text(), actionLabel = stringResource(R.string.retry), onAction = actions.onRetry)
                !state.loaded -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                state.services.isEmpty() -> StateMessage(stringResource(R.string.services_empty))
                else -> LazyColumn(
                    modifier = Modifier
                        .fillMaxSize()
                        .testTag(TAG_SERVICES_LIST),
                    contentPadding = PaddingValues(bottom = spacing.fabClearance),
                ) {
                    if (!state.isOwner) {
                        item { FormHint(stringResource(R.string.services_owner_only), Modifier.padding(spacing.medium)) }
                    }
                    state.groups.forEach { group ->
                        item(key = "group_${group.categoryId}") {
                            Text(
                                group.title ?: stringResource(R.string.services_other_category),
                                style = MaterialTheme.typography.titleSmall,
                                color = MaterialTheme.colorScheme.primary,
                                modifier = Modifier.padding(start = spacing.medium, end = spacing.medium, top = spacing.medium),
                            )
                        }
                        items(group.services, key = { it.id }) { service ->
                            val index = group.services.indexOf(service)
                            ServiceItem(
                                service = service,
                                services = state.services,
                                canMoveUp = index > 0,
                                canMoveDown = index < group.services.lastIndex,
                                showMenu = state.isOwner,
                                menuEnabled = network.canEdit && !state.isBusy,
                                actions = actions,
                            )
                            HorizontalDivider()
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun ServiceItem(
    service: Service,
    services: List<Service>,
    canMoveUp: Boolean,
    canMoveDown: Boolean,
    showMenu: Boolean,
    menuEnabled: Boolean,
    actions: ServicesActions,
) {
    var menu by rememberSaveable { mutableStateOf(false) }
    val details = buildList {
        add(durationText(service.durationMin))
        add(service.price.text(service.priceIsFrom))
        when (service.kind) {
            ServiceKind.Addon -> add(stringResource(R.string.services_kind_addon))
            ServiceKind.Combo -> add(
                stringResource(R.string.services_kind_combo) + comboItemsSuffix(service, services),
            )
            ServiceKind.Main -> Unit
        }
        if (!service.isActive) add(stringResource(R.string.services_inactive))
        if (service.isActive && !service.isBookableOnline) add(stringResource(R.string.services_offline_only))
    }
    ListItem(
        modifier = Modifier
            .clickable { actions.onOpen(service.id) }
            .testTag(TAG_SERVICE_PREFIX + service.id),
        supportingContent = { Text(details.joinToString(" · ")) },
        trailingContent = if (showMenu) {
            {
                Box {
                    IconButton(onClick = { menu = true }, enabled = menuEnabled, modifier = Modifier.testTag(TAG_SERVICE_MENU_PREFIX + service.id)) {
                        Icon(Icons.Filled.MoreVert, contentDescription = stringResource(R.string.action_more))
                    }
                    DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
                        if (canMoveUp) {
                            DropdownMenuItem(text = { Text(stringResource(R.string.services_move_up)) }, onClick = {
                                menu = false
                                actions.onMoveUp(service.id)
                            }, modifier = Modifier.testTag(TAG_MOVE_UP))
                        }
                        if (canMoveDown) {
                            DropdownMenuItem(text = { Text(stringResource(R.string.services_move_down)) }, onClick = {
                                menu = false
                                actions.onMoveDown(service.id)
                            }, modifier = Modifier.testTag(TAG_MOVE_DOWN))
                        }
                        DropdownMenuItem(
                            text = { Text(stringResource(if (service.isActive) R.string.services_turn_off else R.string.services_turn_on)) },
                            onClick = {
                                menu = false
                                actions.onActive(service.id, !service.isActive)
                            },
                            modifier = Modifier.testTag(TAG_TOGGLE_ACTIVE),
                        )
                        DropdownMenuItem(
                            text = { Text(stringResource(if (service.isBookableOnline) R.string.services_online_off else R.string.services_online_on)) },
                            onClick = {
                                menu = false
                                actions.onOnline(service.id, !service.isBookableOnline)
                            },
                            modifier = Modifier.testTag(TAG_TOGGLE_ONLINE),
                        )
                    }
                }
            }
        } else {
            null
        },
    ) {
        Text(service.name)
    }
}

/** ": Манікюр + Педикюр" for a combo whose parts are known. */
private fun comboItemsSuffix(service: Service, services: List<Service>): String {
    val names = service.comboItemIds.mapNotNull { id -> services.firstOrNull { it.id == id }?.name }
    return if (names.isEmpty()) "" else ": " + names.joinToString(" + ")
}

internal const val TAG_SERVICES_LIST = "services_list"
internal const val TAG_SERVICE_NEW = "services_new"
internal const val TAG_SERVICE_PREFIX = "service_"
internal const val TAG_SERVICE_MENU_PREFIX = "service_menu_"
internal const val TAG_MOVE_UP = "service_move_up"
internal const val TAG_MOVE_DOWN = "service_move_down"
internal const val TAG_TOGGLE_ACTIVE = "service_toggle_active"
internal const val TAG_TOGGLE_ONLINE = "service_toggle_online"
