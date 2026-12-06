package ua.nails.feature.settings

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.KeyboardArrowDown
import androidx.compose.material.icons.filled.KeyboardArrowUp
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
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
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.tooling.preview.Preview
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.StaffDetails
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner
import ua.nails.core.ui.tenant.LocalTenantUi

@Composable
fun StaffListRoute(viewModel: StaffListViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { }
    }
    StaffListScreen(
        state = state,
        effects = viewModel.effects,
        onBack = { navigator.goBack() },
        onRetry = viewModel::load,
        onOpen = { navigator.navigate(StaffEditKey(it)) },
        onMove = viewModel::move,
    )
}

/**
 * «Майстри» (architecture 10.4, 10.8): the masters of the studio in the order clients see them, with their calendar
 * color and what is off (online booking, work in the studio, no account). A tap opens «Майстер»; «Вище» / «Нижче» change
 * the order. New masters are added by the operator for now. Only for the studio owner (the server checks it too).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun StaffListScreen(
    state: StaffListUiState,
    effects: Flow<StaffListEffect> = emptyFlow(),
    onBack: () -> Unit = {},
    onRetry: () -> Unit = {},
    onOpen: (String) -> Unit = {},
    onMove: (String, Int) -> Unit = { _, _ -> },
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val enabled = LocalTenantUi.current.isOwner && network.canEdit && !state.isReordering
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is StaffListEffect.ShowError -> snackbars.showSnackbar(resources.getString(effect.error.message))
            }
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = onBack) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back)) }
                },
                title = { Text(stringResource(R.string.staff_title)) },
            )
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(Modifier.padding(padding).fillMaxSize()) {
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = ZoneId.systemDefault(), today = LocalDate.now())
            when {
                state.isLoading -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                state.loadError != null -> StateMessage(text = state.loadError.text(), actionLabel = stringResource(R.string.share_retry), onAction = onRetry)
                else -> LazyColumn(Modifier.fillMaxSize().testTag(TAG_STAFF_LIST)) {
                    item {
                        FormHint(
                            stringResource(R.string.staff_hint),
                            Modifier.padding(horizontal = NailsTheme.spacing.medium, vertical = NailsTheme.spacing.small),
                        )
                    }
                    itemsIndexed(state.staff, key = { _, master -> master.id }) { index, master ->
                        StaffRow(
                            master = master,
                            enabled = enabled,
                            canMoveUp = index > 0,
                            canMoveDown = index < state.staff.lastIndex,
                            onOpen = { onOpen(master.id) },
                            onMove = { onMove(master.id, it) },
                        )
                    }
                }
            }
        }
    }
}

@Composable
private fun StaffRow(
    master: StaffDetails,
    enabled: Boolean,
    canMoveUp: Boolean,
    canMoveDown: Boolean,
    onOpen: () -> Unit,
    onMove: (Int) -> Unit,
) {
    val notes = listOfNotNull(
        stringResource(R.string.staff_inactive).takeIf { !master.isActive },
        stringResource(R.string.staff_not_bookable).takeIf { master.isActive && !master.isBookable },
        stringResource(R.string.staff_no_account).takeIf { !master.hasAccount },
    )
    ListItem(
        modifier = Modifier
            .clickable(enabled = enabled, onClick = onOpen)
            .testTag(TAG_STAFF_ITEM_PREFIX + master.id),
        leadingContent = { StaffColor(master.color) },
        supportingContent = { Text(notes.ifEmpty { listOf(stringResource(R.string.staff_bookable)) }.joinToString(" · ")) },
        trailingContent = {
            Column {
                IconButton(onClick = { onMove(-1) }, enabled = enabled && canMoveUp, modifier = Modifier.testTag(TAG_STAFF_UP_PREFIX + master.id)) {
                    Icon(Icons.Filled.KeyboardArrowUp, contentDescription = stringResource(R.string.move_up))
                }
                IconButton(onClick = { onMove(1) }, enabled = enabled && canMoveDown, modifier = Modifier.testTag(TAG_STAFF_DOWN_PREFIX + master.id)) {
                    Icon(Icons.Filled.KeyboardArrowDown, contentDescription = stringResource(R.string.move_down))
                }
            }
        },
    ) {
        Text(master.displayName)
    }
}

/** The master's calendar color (data from the server, the one exception to «colors only from the theme»), or an outline. */
@Composable
internal fun StaffColor(hex: String?) {
    val color = remember(hex) { hex?.let(::parseHexColor) }
    Box(
        Modifier
            .size(NailsTheme.spacing.swatchSize)
            .background(color ?: MaterialTheme.colorScheme.surfaceVariant, CircleShape),
    )
}

const val TAG_STAFF_LIST = "staff_list"
const val TAG_STAFF_ITEM_PREFIX = "staff_item_"
const val TAG_STAFF_UP_PREFIX = "staff_up_"
const val TAG_STAFF_DOWN_PREFIX = "staff_down_"

@Preview(showBackground = true)
@Composable
private fun StaffListScreenPreview() {
    NailsTheme {
        StaffListScreen(
            state = StaffListUiState(
                isLoading = false,
                staff = listOf(
                    StaffDetails("1", "Олена", null, "#7b5bd6", 0, isBookable = true, isActive = true, hasAccount = true, version = 1),
                    StaffDetails("2", "Ірина", null, null, 1, isBookable = false, isActive = true, hasAccount = false, version = 1),
                ),
            ),
        )
    }
}
