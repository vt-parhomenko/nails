package ua.nails.feature.clients

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.Search
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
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
import androidx.compose.ui.text.style.TextOverflow
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.Client
import ua.nails.core.model.UaPhone
import ua.nails.core.ui.error.text
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner

@Composable
fun ClientMergeRoute(clientId: String) {
    val viewModel = hiltViewModel<ClientMergeViewModel, ClientMergeViewModel.Factory>(creationCallback = { it.create(clientId) })
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    ClientMergeScreen(
        state = state,
        effects = viewModel.effects,
        onBack = { navigator.goBack() },
        // The card this screen came from is the one that stayed; it re-reads itself when shown again.
        onMerged = { navigator.goBack() },
        onRetry = viewModel::load,
        onQueryChange = viewModel::onQueryChange,
        onRetrySearch = viewModel::retrySearch,
        onSelect = viewModel::select,
        onConfirm = viewModel::confirm,
        onDismiss = viewModel::dismiss,
    )
}

/**
 * «Об'єднати з…» (architecture 10.4): a search with candidates (the start of the card's name), a tap on a client and
 * a confirmation that says what moves and what stays. Online only.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ClientMergeScreen(
    state: ClientMergeUiState,
    effects: Flow<ClientMergeEffect> = emptyFlow(),
    onBack: () -> Unit = {},
    onMerged: (String) -> Unit = {},
    onRetry: () -> Unit = {},
    onQueryChange: (String) -> Unit = {},
    onRetrySearch: () -> Unit = {},
    onSelect: (Client) -> Unit = {},
    onConfirm: () -> Unit = {},
    onDismiss: () -> Unit = {},
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val spacing = NailsTheme.spacing
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is ClientMergeEffect.Merged -> onMerged(effect.intoClientId)
                is ClientMergeEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
                is ClientMergeEffect.ShowText -> snackbars.showSnackbar(effect.text)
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
                title = { Text(stringResource(R.string.client_merge_title)) },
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
            val target = state.target
            when {
                target != null -> {
                    Text(
                        stringResource(R.string.client_merge_hint, target.displayName),
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        modifier = Modifier.padding(horizontal = spacing.medium, vertical = spacing.small),
                    )
                    OutlinedTextField(
                        value = state.query,
                        onValueChange = onQueryChange,
                        leadingIcon = { Icon(Icons.Filled.Search, contentDescription = null) },
                        placeholder = { Text(stringResource(R.string.clients_search)) },
                        singleLine = true,
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(horizontal = spacing.medium)
                            .testTag(TAG_MERGE_SEARCH),
                    )
                    if (state.isSearching) LinearProgressIndicator(Modifier.fillMaxWidth().padding(top = spacing.small))
                    when {
                        state.searchError != null && state.results.isEmpty() -> StateMessage(
                            text = state.searchError.text(),
                            actionLabel = stringResource(R.string.clients_retry),
                            onAction = onRetrySearch,
                        )
                        state.results.isEmpty() && !state.isSearching -> StateMessage(text = stringResource(R.string.clients_not_found))
                        else -> LazyColumn(Modifier.fillMaxSize().testTag(TAG_MERGE_RESULTS)) {
                            items(state.results, key = { it.id }) { client ->
                                ListItem(
                                    supportingContent = {
                                        Text(
                                            listOfNotNull(
                                                client.phone?.let(UaPhone::display) ?: stringResource(R.string.client_no_phone),
                                                stringResource(R.string.clients_visits, client.visitsCount),
                                            ).joinToString(" · "),
                                        )
                                    },
                                    modifier = Modifier
                                        .clickable(enabled = network.canEdit) { onSelect(client) }
                                        .testTag(TAG_MERGE_ROW_PREFIX + client.id),
                                ) {
                                    Text(
                                        client.displayName.ifBlank { stringResource(R.string.client_unnamed) },
                                        maxLines = 1,
                                        overflow = TextOverflow.Ellipsis,
                                    )
                                }
                            }
                        }
                    }
                }
                state.isLoading -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                state.loadError != null -> StateMessage(
                    text = state.loadError.text(),
                    actionLabel = stringResource(R.string.clients_retry),
                    onAction = onRetry,
                )
            }
        }
    }
    val target = state.target
    val selected = state.selected
    if (target != null && selected != null) {
        val stays = target.displayName.ifBlank { stringResource(R.string.client_unnamed) }
        val goes = selected.displayName.ifBlank { stringResource(R.string.client_unnamed) }
        AlertDialog(
            onDismissRequest = onDismiss,
            title = { Text(stringResource(R.string.client_merge_confirm_title, goes, stays)) },
            text = { Text(stringResource(R.string.client_merge_confirm_text, goes, stays)) },
            confirmButton = {
                TextButton(
                    onClick = onConfirm,
                    enabled = network.canEdit && !state.isMerging,
                    modifier = Modifier.testTag(TAG_MERGE_CONFIRM),
                ) { if (state.isMerging) ButtonProgress() else Text(stringResource(R.string.client_merge_confirm)) }
            },
            dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.dialog_back)) } },
        )
    }
}

internal const val TAG_MERGE_SEARCH = "merge_search"
internal const val TAG_MERGE_RESULTS = "merge_results"
internal const val TAG_MERGE_ROW_PREFIX = "merge_row_"
internal const val TAG_MERGE_CONFIRM = "merge_confirm"
