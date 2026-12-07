package ua.nails.feature.clients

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
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.Clear
import androidx.compose.material.icons.filled.Lock
import androidx.compose.material.icons.filled.Search
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExtendedFloatingActionButton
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
import ua.nails.core.model.Client
import ua.nails.core.model.UaPhone
import ua.nails.core.ui.error.text
import ua.nails.core.ui.navigation.ClientKey
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

@Composable
fun ClientsRoute() {
    val viewModel = hiltViewModel<ClientsViewModel>()
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { viewModel.onHidden() }
    }
    ClientsScreen(
        state = state,
        effects = viewModel.effects,
        onQueryChange = viewModel::onQueryChange,
        onSelectFilter = viewModel::selectFilter,
        onRetry = viewModel::reload,
        onLoadMore = viewModel::loadMore,
        onOpen = { navigator.navigate(ClientKey(it)) },
        onNewClient = { name -> navigator.navigate(ClientFormKey(name = name)) },
    )
}

/**
 * «Клієнти» (architecture 10.4): search by name or phone, «Усі» / «Чорний список», the list by name; the next page
 * loads at the end of the list. Online only: offline the last loaded list stays under the banner and «Новий клієнт»
 * is hidden (a FAB has no disabled state).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ClientsScreen(
    state: ClientsUiState,
    effects: Flow<ClientsEffect> = emptyFlow(),
    onQueryChange: (String) -> Unit = {},
    onSelectFilter: (ClientsFilter) -> Unit = {},
    onRetry: () -> Unit = {},
    onLoadMore: () -> Unit = {},
    onOpen: (String) -> Unit = {},
    onNewClient: (String?) -> Unit = {},
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val spacing = NailsTheme.spacing
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is ClientsEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
            }
        }
    }
    Scaffold(
        topBar = { TopAppBar(title = { Text(stringResource(R.string.clients_title)) }) },
        floatingActionButton = {
            if (network.canEdit) {
                ExtendedFloatingActionButton(
                    onClick = { onNewClient(state.query.trim().takeIf { it.isNotEmpty() && it.none(Char::isDigit) }) },
                    icon = { Icon(Icons.Filled.Add, contentDescription = null) },
                    text = { Text(stringResource(R.string.clients_new)) },
                    modifier = Modifier.testTag(TAG_NEW_CLIENT),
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
            OutlinedTextField(
                value = state.query,
                onValueChange = onQueryChange,
                leadingIcon = { Icon(Icons.Filled.Search, contentDescription = null) },
                trailingIcon = if (state.query.isNotEmpty()) {
                    {
                        IconButton(onClick = { onQueryChange("") }) {
                            Icon(Icons.Filled.Clear, contentDescription = stringResource(R.string.clients_search_clear))
                        }
                    }
                } else {
                    null
                },
                placeholder = { Text(stringResource(R.string.clients_search)) },
                singleLine = true,
                modifier = Modifier
                    .fillMaxWidth()
                    .padding(horizontal = spacing.medium)
                    .testTag(TAG_CLIENTS_SEARCH),
            )
            LazyRow(
                contentPadding = PaddingValues(horizontal = spacing.medium, vertical = spacing.small),
                horizontalArrangement = Arrangement.spacedBy(spacing.small),
            ) {
                items(ClientsFilter.entries) { filter ->
                    FilterChip(
                        selected = state.filter == filter,
                        onClick = { onSelectFilter(filter) },
                        label = { Text(stringResource(filter.labelRes())) },
                        leadingIcon = if (filter == ClientsFilter.Blocked) {
                            { Icon(Icons.Filled.Lock, contentDescription = null) }
                        } else {
                            null
                        },
                        modifier = Modifier.testTag(TAG_CLIENTS_FILTER_PREFIX + filter.name),
                    )
                }
            }
            if (state.isLoading && state.clients.isNotEmpty()) LinearProgressIndicator(Modifier.fillMaxWidth())
            when {
                state.clients.isEmpty() && state.error != null -> StateMessage(
                    text = state.error.text(),
                    actionLabel = stringResource(R.string.clients_retry),
                    onAction = onRetry,
                )
                state.clients.isEmpty() && (state.isLoading || state.shown == null) ->
                    Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                state.clients.isEmpty() -> StateMessage(text = stringResource(emptyText(state)))
                else -> ClientsList(state, onLoadMore, onOpen)
            }
        }
    }
}

@Composable
private fun ClientsList(state: ClientsUiState, onLoadMore: () -> Unit, onOpen: (String) -> Unit) {
    LazyColumn(
        modifier = Modifier
            .fillMaxSize()
            .testTag(TAG_CLIENTS_LIST),
        // Room under the last row for «Новий клієнт».
        contentPadding = PaddingValues(bottom = NailsTheme.spacing.fabClearance),
    ) {
        items(state.clients, key = { it.id }) { client -> ClientRow(client, onOpen) }
        if (state.nextCursor != null && state.shown == state.request) {
            item(key = "more") {
                // Reaching the end of the list asks for the next page; after a failure the button asks again.
                LaunchedEffect(state.nextCursor) { onLoadMore() }
                Box(
                    Modifier
                        .fillMaxWidth()
                        .padding(NailsTheme.spacing.medium),
                    contentAlignment = Alignment.Center,
                ) {
                    if (state.isLoadingMore) {
                        CircularProgressIndicator()
                    } else {
                        OutlinedButton(onClick = onLoadMore, modifier = Modifier.testTag(TAG_CLIENTS_MORE)) {
                            Text(stringResource(R.string.action_show_more))
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun ClientRow(client: Client, onOpen: (String) -> Unit) {
    val details = listOfNotNull(
        client.phone?.let(UaPhone::display) ?: stringResource(R.string.client_no_phone),
        stringResource(R.string.clients_visits, client.visitsCount),
    ).joinToString(" · ")
    ListItem(
        supportingContent = {
            Column {
                Text(details, maxLines = 1, overflow = TextOverflow.Ellipsis)
                if (client.isBlocked) {
                    Text(
                        stringResource(R.string.clients_blocked_label),
                        style = MaterialTheme.typography.labelLarge,
                        color = MaterialTheme.colorScheme.error,
                    )
                }
            }
        },
        modifier = Modifier
            .clickable { onOpen(client.id) }
            .testTag(TAG_CLIENT_ROW_PREFIX + client.id),
    ) {
        Text(client.displayName.ifBlank { stringResource(R.string.client_unnamed) }, maxLines = 1, overflow = TextOverflow.Ellipsis)
    }
}

private fun emptyText(state: ClientsUiState): Int = when {
    state.isSearch -> R.string.clients_not_found
    state.filter == ClientsFilter.Blocked -> R.string.clients_blocked_empty
    else -> R.string.clients_empty
}

private fun ClientsFilter.labelRes(): Int = when (this) {
    ClientsFilter.All -> R.string.clients_filter_all
    ClientsFilter.Blocked -> R.string.clients_filter_blocked
}

internal const val TAG_CLIENTS_SEARCH = "clients_search"
internal const val TAG_CLIENTS_LIST = "clients_list"
internal const val TAG_CLIENTS_FILTER_PREFIX = "clients_filter_"
internal const val TAG_CLIENT_ROW_PREFIX = "clients_row_"
internal const val TAG_NEW_CLIENT = "clients_new"
internal const val TAG_CLIENTS_MORE = "clients_more"
