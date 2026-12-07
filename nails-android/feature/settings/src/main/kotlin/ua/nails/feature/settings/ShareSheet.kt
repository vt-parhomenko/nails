package ua.nails.feature.settings

import android.content.ActivityNotFoundException
import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import androidx.annotation.StringRes
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.Send
import androidx.compose.material.icons.filled.AccountBox
import androidx.compose.material.icons.filled.Call
import androidx.compose.material.icons.filled.Share
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.ListItem
import androidx.compose.material3.ListItemDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.SnackbarResult
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.tooling.preview.Preview
import androidx.core.net.toUri
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.launch
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.icon.NailsIcons
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.TenantShare
import ua.nails.core.ui.error.text
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.navigation.ProfileKey

@Composable
fun ShareRoute(viewModel: ShareViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    val context = LocalContext.current
    ShareSheet(
        state = state,
        effects = viewModel.effects,
        actions = ShareActions(
            onSend = { text -> context.shareText(text) },
            onShowQr = { navigator.navigate(ShareQrKey) },
            onSaveQr = viewModel::saveQr,
            onShareImage = { uri -> context.shareImage(uri) },
            onShareLink = { url -> context.shareText(url) },
            onCopy = { label, text -> context.copy(label, text) },
            onOpen = { url -> context.open(url) },
            onRetry = viewModel::refresh,
            onOpenProfile = { navigator.navigate(ProfileKey) },
        ),
    )
}

/** What the sheet does outside itself; [onCopy] returns whether the app must confirm (Android 13+ shows its own). */
data class ShareActions(
    val onSend: (String) -> Unit = {},
    val onShowQr: () -> Unit = {},
    val onSaveQr: () -> Unit = {},
    val onShareImage: (Uri) -> Unit = {},
    val onShareLink: (String) -> Unit = {},
    val onCopy: (label: String, text: String) -> Boolean = { _, _ -> false },
    val onOpen: (String) -> Unit = {},
    val onRetry: () -> Unit = {},
    /** Null until the «Профіль» screen exists (plan 1.4.5): the «Додати … у профілі» rows only tell where to add. */
    val onOpenProfile: (() -> Unit)? = null,
)

/**
 * The content of the «Поділитись» bottom sheet (architecture 10.10; the sheet itself is the scene of `ShareKey`):
 * the booking link through the system menu, the QR code on the screen and as a picture, Telegram bot (only when
 * connected), Viber and Instagram. Standard list items and text buttons (architecture 1.5). Works offline with the
 * stored links.
 */
@Composable
fun ShareSheet(state: ShareUiState, effects: Flow<ShareEffect> = emptyFlow(), actions: ShareActions = ShareActions()) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val scope = rememberCoroutineScope()
    LaunchedEffect(effects) {
        effects.collect { effect ->
            when (effect) {
                is ShareEffect.QrSaved -> {
                    val result = snackbars.showSnackbar(
                        message = resources.getString(R.string.share_qr_saved),
                        actionLabel = resources.getString(R.string.share_qr_saved_share),
                    )
                    if (result == SnackbarResult.ActionPerformed) actions.onShareImage(effect.uri)
                }
                ShareEffect.QrNotSaved -> snackbars.showSnackbar(resources.getString(R.string.share_qr_not_saved))
            }
        }
    }
    val copy: (Int, String) -> Unit = { label, text ->
        if (actions.onCopy(resources.getString(label), text)) {
            scope.launch { snackbars.showSnackbar(resources.getString(R.string.share_copied)) }
        }
    }

    Box(Modifier.fillMaxWidth()) {
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .verticalScroll(rememberScrollState())
                .testTag(TAG_SHARE_SHEET),
        ) {
            Text(
                text = stringResource(R.string.share_title),
                style = MaterialTheme.typography.titleLarge,
                modifier = Modifier.padding(horizontal = NailsTheme.spacing.large, vertical = NailsTheme.spacing.small),
            )
            val share = state.share
            when {
                share != null -> ShareItems(share, state.isSavingQr, actions, copy)
                state.error != null -> StateMessage(
                    text = stringResource(R.string.share_not_loaded, state.error.text()),
                    actionLabel = stringResource(R.string.share_retry),
                    onAction = actions.onRetry,
                )
                else -> Box(
                    Modifier
                        .fillMaxWidth()
                        .padding(NailsTheme.spacing.large),
                    contentAlignment = Alignment.Center,
                ) { CircularProgressIndicator() }
            }
        }
        SnackbarHost(snackbars, modifier = Modifier.align(Alignment.BottomCenter))
    }
}

@Composable
private fun ShareItems(share: TenantShare, isSavingQr: Boolean, actions: ShareActions, copy: (Int, String) -> Unit) {
    val sendText = stringResource(R.string.share_booking_text, share.bookingUrl)
    Action(Icons.Filled.Share, R.string.share_send_link, TAG_SHARE_SEND, supporting = QrCodes.shortAddress(share.bookingUrl)) {
        actions.onSend(sendText)
    }
    Action(NailsIcons.QrCode, R.string.share_show_qr, TAG_SHARE_SHOW_QR, supporting = stringResource(R.string.share_show_qr_hint)) {
        actions.onShowQr()
    }
    ListItem(
        modifier = Modifier
            .clickable(enabled = !isSavingQr, onClick = actions.onSaveQr)
            .testTag(TAG_SHARE_SAVE_QR),
        leadingContent = { if (isSavingQr) ButtonProgress() else Icon(NailsIcons.Download, contentDescription = null) },
        supportingContent = { Text(stringResource(R.string.share_save_qr_hint)) },
    ) { Text(stringResource(R.string.share_save_qr)) }
    HorizontalDivider()

    share.telegram?.let { telegram ->
        Contact(
            icon = Icons.AutoMirrored.Filled.Send,
            title = stringResource(R.string.share_telegram),
            supporting = "@${telegram.username}",
            problem = if (telegram.hasProblem) stringResource(R.string.share_telegram_problem) else null,
            tag = TAG_SHARE_TELEGRAM,
        ) {
            TextButton(onClick = { actions.onShareLink(telegram.url) }) { Text(stringResource(R.string.share_share)) }
            TextButton(onClick = { copy(R.string.share_telegram, telegram.url) }) { Text(stringResource(R.string.share_copy)) }
        }
    }
    val viber = share.viber
    if (viber != null) {
        Contact(Icons.Filled.Call, stringResource(R.string.share_viber), QrCodes.viberAddress(viber.url), tag = TAG_SHARE_VIBER) {
            TextButton(onClick = { actions.onShareLink(viber.url) }) { Text(stringResource(R.string.share_share)) }
            TextButton(onClick = { copy(R.string.share_viber, viber.url) }) { Text(stringResource(R.string.share_copy)) }
        }
    } else {
        AddToProfile(R.string.share_add_viber, R.string.share_add_viber_hint, TAG_SHARE_ADD_VIBER, actions.onOpenProfile)
    }
    val instagram = share.instagram
    if (instagram != null) {
        Contact(Icons.Filled.AccountBox, stringResource(R.string.share_instagram), "@${instagram.username}", tag = TAG_SHARE_INSTAGRAM) {
            TextButton(onClick = { actions.onOpen(instagram.url) }) { Text(stringResource(R.string.share_open_profile)) }
            TextButton(onClick = { copy(R.string.share_instagram_bio, share.instagramBioUrl) }) {
                Text(stringResource(R.string.share_copy_bio))
            }
        }
    } else {
        AddToProfile(R.string.share_add_instagram, R.string.share_add_instagram_hint, TAG_SHARE_ADD_INSTAGRAM, actions.onOpenProfile)
    }
}

@Composable
private fun Action(icon: ImageVector, @StringRes title: Int, tag: String, supporting: String? = null, onClick: () -> Unit) {
    ListItem(
        modifier = Modifier
            .clickable(onClick = onClick)
            .testTag(tag),
        leadingContent = { Icon(icon, contentDescription = null) },
        supportingContent = supporting?.let { { Text(it) } },
    ) { Text(stringResource(title)) }
}

/** A messenger of the master: what it is, the link, and its actions as text buttons under it. */
@Composable
private fun Contact(
    icon: ImageVector,
    title: String,
    supporting: String,
    tag: String,
    problem: String? = null,
    buttons: @Composable () -> Unit,
) {
    Column(Modifier.testTag(tag)) {
        ListItem(
            leadingContent = { Icon(icon, contentDescription = null) },
            supportingContent = {
                Column {
                    Text(supporting)
                    problem?.let { Text(it, color = MaterialTheme.colorScheme.error) }
                }
            },
        ) { Text(title) }
        Row(Modifier.padding(start = NailsTheme.spacing.extraLarge + NailsTheme.spacing.large)) { buttons() }
    }
}

@Composable
private fun AddToProfile(@StringRes title: Int, @StringRes hint: Int, tag: String, onOpenProfile: (() -> Unit)?) {
    ListItem(
        modifier = Modifier
            .then(if (onOpenProfile != null) Modifier.clickable(onClick = onOpenProfile) else Modifier)
            .testTag(tag),
        colors = ListItemDefaults.colors(headlineColor = MaterialTheme.colorScheme.onSurfaceVariant),
        supportingContent = { Text(stringResource(hint)) },
    ) { Text(stringResource(title)) }
}

// System actions (architecture 10.10): the share menu, the clipboard, a link in another app.

private fun Context.shareText(text: String) {
    val send = Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, text)
    startActivity(Intent.createChooser(send, null))
}

private fun Context.shareImage(uri: Uri) {
    val send = Intent(Intent.ACTION_SEND)
        .setType("image/png")
        .putExtra(Intent.EXTRA_STREAM, uri)
        .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
    startActivity(Intent.createChooser(send, null))
}

/** Returns true below Android 13: there the system does not confirm copying, so the app says it itself. */
private fun Context.copy(label: String, text: String): Boolean {
    getSystemService(ClipboardManager::class.java).setPrimaryClip(ClipData.newPlainText(label, text))
    return Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU
}

private fun Context.open(url: String) {
    try {
        startActivity(Intent(Intent.ACTION_VIEW, url.toUri()))
    } catch (_: ActivityNotFoundException) {
        shareText(url)
    }
}

internal const val TAG_SHARE_SHEET = "share_sheet"
internal const val TAG_SHARE_SEND = "share_send"
internal const val TAG_SHARE_SHOW_QR = "share_show_qr"
internal const val TAG_SHARE_SAVE_QR = "share_save_qr"
internal const val TAG_SHARE_TELEGRAM = "share_telegram"
internal const val TAG_SHARE_VIBER = "share_viber"
internal const val TAG_SHARE_INSTAGRAM = "share_instagram"
internal const val TAG_SHARE_ADD_VIBER = "share_add_viber"
internal const val TAG_SHARE_ADD_INSTAGRAM = "share_add_instagram"

@Preview(showBackground = true)
@Composable
private fun ShareSheetPreview() {
    NailsTheme {
        ShareSheet(
            state = ShareUiState(
                share = TenantShare(
                    bookingUrl = "https://example.ua/olena/book?src=link",
                    qrUrl = "https://example.ua/olena/book?src=qr",
                    instagramBioUrl = "https://example.ua/olena/book?src=ig",
                    landingUrl = "https://example.ua/olena",
                    qrCaption = "Онлайн-запис · Олена Манікюр",
                ),
            ),
        )
    }
}
