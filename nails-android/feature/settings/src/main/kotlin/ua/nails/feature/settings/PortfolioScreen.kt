package ua.nails.feature.settings

import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.MoreVert
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.ExtendedFloatingActionButton
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.ListItem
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
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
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
import ua.nails.core.model.PhotoStatus
import ua.nails.core.model.PortfolioItem
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner
import ua.nails.core.ui.tenant.LocalTenantUi

@Composable
fun PortfolioRoute(viewModel: PortfolioViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { viewModel.onHidden() }
    }
    PortfolioScreen(
        state = state,
        effects = viewModel.effects,
        onBack = { navigator.goBack() },
        onRetry = viewModel::load,
        onAdd = viewModel::add,
        onCaption = viewModel::setCaption,
        onMove = viewModel::move,
        onDelete = viewModel::delete,
    )
}

/**
 * «Портфоліо» (architecture 10.4): a list of photos with a caption, the menu «Підпис» / «Вище» / «Нижче» /
 * «Видалити», and «Додати фото» from the system photo picker (no storage permission). Standard components only.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun PortfolioScreen(
    state: PortfolioUiState,
    effects: Flow<PortfolioEffect> = emptyFlow(),
    onBack: () -> Unit = {},
    onRetry: () -> Unit = {},
    onAdd: (List<String>) -> Unit = {},
    onCaption: (String, String) -> Unit = { _, _ -> },
    onMove: (String, Int) -> Unit = { _, _ -> },
    onDelete: (String) -> Unit = {},
) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val canChange = LocalTenantUi.current.isOwner
    val enabled = canChange && network.canEdit
    var captionOf by rememberSaveable { mutableStateOf<String?>(null) }
    var deleteOf by rememberSaveable { mutableStateOf<String?>(null) }
    val picker = rememberLauncherForActivityResult(
        ActivityResultContracts.PickMultipleVisualMedia(PortfolioItem.MAX_ITEMS),
    ) { uris -> onAdd(uris.map { it.toString() }) }
    LaunchedEffect(effects) {
        effects.collect { effect ->
            val text = when (effect) {
                is PortfolioEffect.ShowError -> resources.getString(effect.error.message)
                is PortfolioEffect.ShowText -> effect.text
                is PortfolioEffect.Skipped -> listOfNotNull(
                    effect.tooSmall.takeIf { it > 0 }?.let { resources.getQuantityString(R.plurals.portfolio_skipped_small, it, it) },
                    effect.unreadable.takeIf { it > 0 }?.let { resources.getQuantityString(R.plurals.portfolio_skipped_unreadable, it, it) },
                    effect.overLimit.takeIf { it > 0 }?.let { resources.getQuantityString(R.plurals.portfolio_skipped_limit, it, it, PortfolioItem.MAX_ITEMS) },
                ).joinToString(" ")
            }
            snackbars.showSnackbar(text)
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = onBack) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back)) }
                },
                title = { Text(stringResource(R.string.portfolio_title_count, state.items.size, PortfolioItem.MAX_ITEMS)) },
            )
        },
        floatingActionButton = {
            // A FAB has no disabled state in Material 3: hidden offline, while uploading and at the limit (as elsewhere).
            if (enabled && state.upload == null && state.freeSlots > 0 && !state.isLoading && state.loadError == null) {
                ExtendedFloatingActionButton(
                    onClick = { picker.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly)) },
                    icon = { Icon(Icons.Filled.Add, contentDescription = null) },
                    text = { Text(stringResource(R.string.portfolio_add)) },
                    modifier = Modifier.testTag(TAG_PORTFOLIO_ADD),
                )
            }
        },
        snackbarHost = { SnackbarHost(snackbars) },
    ) { padding ->
        Column(Modifier.padding(padding).fillMaxSize()) {
            if (!network.isOnline) OfflineBanner(updatedAt = null, zone = ZoneId.systemDefault(), today = LocalDate.now())
            state.upload?.let { progress ->
                Column(Modifier.padding(NailsTheme.spacing.medium).testTag(TAG_PORTFOLIO_UPLOAD)) {
                    Text(stringResource(R.string.portfolio_uploading, progress.done + 1, progress.total))
                    LinearProgressIndicator(progress = { progress.done.toFloat() / progress.total }, modifier = Modifier.fillMaxWidth())
                }
            }
            when {
                state.isLoading -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                state.loadError != null -> StateMessage(text = state.loadError.text(), actionLabel = stringResource(R.string.share_retry), onAction = onRetry)
                state.items.isEmpty() -> StateMessage(text = stringResource(if (canChange) R.string.portfolio_empty else R.string.portfolio_empty_master))
                else -> LazyColumn(
                    modifier = Modifier.fillMaxSize().testTag(TAG_PORTFOLIO_LIST),
                    contentPadding = PaddingValues(bottom = NailsTheme.spacing.fabClearance),
                ) {
                    item { FormHint(stringResource(R.string.portfolio_hint), Modifier.padding(horizontal = NailsTheme.spacing.medium, vertical = NailsTheme.spacing.small)) }
                    itemsIndexed(state.items, key = { _, item -> item.id }) { index, item ->
                        PortfolioRow(
                            item = item,
                            busy = item.id in state.busyIds,
                            enabled = enabled && !state.isReordering,
                            canMoveUp = index > 0,
                            canMoveDown = index < state.items.lastIndex,
                            onCaption = { captionOf = item.id },
                            onMove = { onMove(item.id, it) },
                            onDelete = { deleteOf = item.id },
                        )
                    }
                }
            }
        }
    }
    state.items.firstOrNull { it.id == captionOf }?.let { item ->
        CaptionDialog(item.caption.orEmpty(), onDismiss = { captionOf = null }) { text ->
            captionOf = null
            onCaption(item.id, text)
        }
    }
    if (deleteOf != null) {
        AlertDialog(
            onDismissRequest = { deleteOf = null },
            title = { Text(stringResource(R.string.portfolio_delete_title)) },
            text = { Text(stringResource(R.string.portfolio_delete_text)) },
            confirmButton = {
                TextButton(
                    onClick = {
                        deleteOf?.let(onDelete)
                        deleteOf = null
                    },
                    modifier = Modifier.testTag(TAG_PORTFOLIO_DELETE_CONFIRM),
                ) { Text(stringResource(R.string.portfolio_delete)) }
            },
            dismissButton = { TextButton(onClick = { deleteOf = null }) { Text(stringResource(R.string.more_cancel)) } },
        )
    }
}

@Composable
private fun PortfolioRow(
    item: PortfolioItem,
    busy: Boolean,
    enabled: Boolean,
    canMoveUp: Boolean,
    canMoveDown: Boolean,
    onCaption: () -> Unit,
    onMove: (Int) -> Unit,
    onDelete: () -> Unit,
) {
    var menu by remember { mutableStateOf(false) }
    ListItem(
        modifier = Modifier.testTag(TAG_PORTFOLIO_ITEM_PREFIX + item.id),
        leadingContent = { PhotoThumbnail(item.thumbnailUrl, busy || item.status == PhotoStatus.Processing) },
        supportingContent = when (item.status) {
            PhotoStatus.Processing -> ({ Text(stringResource(R.string.photo_processing)) })
            PhotoStatus.Failed -> ({ Text(stringResource(R.string.photo_failed)) })
            PhotoStatus.Ready -> null
        },
        trailingContent = {
            Box {
                IconButton(onClick = { menu = true }, enabled = enabled, modifier = Modifier.testTag(TAG_PORTFOLIO_MENU_PREFIX + item.id)) {
                    Icon(Icons.Filled.MoreVert, contentDescription = stringResource(R.string.portfolio_menu))
                }
                DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
                    DropdownMenuItem(text = { Text(stringResource(R.string.portfolio_caption)) }, onClick = { menu = false; onCaption() })
                    if (canMoveUp) DropdownMenuItem(text = { Text(stringResource(R.string.move_up)) }, onClick = { menu = false; onMove(-1) })
                    if (canMoveDown) DropdownMenuItem(text = { Text(stringResource(R.string.move_down)) }, onClick = { menu = false; onMove(1) })
                    DropdownMenuItem(text = { Text(stringResource(R.string.portfolio_delete)) }, onClick = { menu = false; onDelete() })
                }
            }
        },
    ) {
        Text(item.caption ?: stringResource(R.string.portfolio_no_caption))
    }
}

@Composable
private fun CaptionDialog(initial: String, onDismiss: () -> Unit, onSave: (String) -> Unit) {
    var text by rememberSaveable { mutableStateOf(initial) }
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(stringResource(R.string.portfolio_caption)) },
        text = {
            OutlinedTextField(
                value = text,
                onValueChange = { text = it.replace('\n', ' ').take(PortfolioItem.CAPTION_MAX_LENGTH) },
                label = { Text(stringResource(R.string.portfolio_caption_label)) },
                singleLine = true,
                modifier = Modifier.testTag(TAG_PORTFOLIO_CAPTION_FIELD),
            )
        },
        confirmButton = { TextButton(onClick = { onSave(text) }, modifier = Modifier.testTag(TAG_PORTFOLIO_CAPTION_SAVE)) { Text(stringResource(R.string.profile_save)) } },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.more_cancel)) } },
    )
}

const val TAG_PORTFOLIO_LIST = "portfolio_list"
const val TAG_PORTFOLIO_ADD = "portfolio_add"
const val TAG_PORTFOLIO_UPLOAD = "portfolio_upload"
const val TAG_PORTFOLIO_ITEM_PREFIX = "portfolio_item_"
const val TAG_PORTFOLIO_MENU_PREFIX = "portfolio_menu_"
const val TAG_PORTFOLIO_CAPTION_FIELD = "portfolio_caption_field"
const val TAG_PORTFOLIO_CAPTION_SAVE = "portfolio_caption_save"
const val TAG_PORTFOLIO_DELETE_CONFIRM = "portfolio_delete_confirm"

@Preview(showBackground = true)
@Composable
private fun PortfolioScreenPreview() {
    NailsTheme {
        PortfolioScreen(
            state = PortfolioUiState(
                isLoading = false,
                items = listOf(
                    PortfolioItem("1", PhotoStatus.Ready, 800, 600, null, null, "Френч", null, null, 0, 1),
                    PortfolioItem("2", PhotoStatus.Processing, null, null, null, null, null, null, null, 1, 1),
                ),
            ),
        )
    }
}
