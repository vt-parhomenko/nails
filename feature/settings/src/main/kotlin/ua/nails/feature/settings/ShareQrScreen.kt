package ua.nails.feature.settings

import android.app.Activity
import android.content.Context
import android.content.ContextWrapper
import android.view.Window
import android.view.WindowManager
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Close
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.FilterQuality
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.window.DialogWindowProvider
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import dagger.hilt.android.lifecycle.HiltViewModel
import javax.inject.Inject
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.stateIn
import ua.nails.core.data.AppearanceRepository
import ua.nails.core.data.ShareRepository
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.designsystem.theme.QrColors
import ua.nails.core.designsystem.theme.qrColors
import ua.nails.core.model.TenantShare
import ua.nails.core.ui.navigation.LocalNavigator

data class ShareQrUiState(val share: TenantShare? = null, val colors: QrColors? = null)

/** The stored links (no request: the sheet has just refreshed them) and the colors of the current scheme. */
@HiltViewModel
class ShareQrViewModel @Inject constructor(
    repository: ShareRepository,
    appearances: AppearanceRepository,
) : ViewModel() {
    val state: StateFlow<ShareQrUiState> = combine(repository.share, appearances.appearance) { share, appearance ->
        ShareQrUiState(share, qrColors(appearance.colorScheme))
    }.stateIn(viewModelScope, SharingStarted.WhileSubscribed(STOP_TIMEOUT_MS), ShareQrUiState())

    private companion object {
        const val STOP_TIMEOUT_MS = 5_000L
    }
}

@Composable
fun ShareQrRoute(viewModel: ShareQrViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    ShareQrScreen(state = state, onClose = { navigator.goBack() })
}

/**
 * «Показати QR-код» (architecture 10.10): the code over the whole screen for a client to scan from the master's
 * phone, the caption and the link under it. While it is shown the window is at full brightness and the screen does
 * not go off; "back" or the cross closes it. Dark on light in any mode ([QrColors]).
 */
@Composable
fun ShareQrScreen(state: ShareQrUiState, onClose: () -> Unit = {}) {
    val share = state.share
    val colors = state.colors
    if (share == null || colors == null) {
        Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
        return
    }
    FullBrightness()
    val bitmap = remember(share.qrUrl, colors) { QrCodes.screenBitmap(share.qrUrl, colors).asImageBitmap() }
    val description = stringResource(R.string.share_qr_description, share.qrUrl)
    Box(
        modifier = Modifier
            .fillMaxSize()
            .background(colors.background)
            .safeDrawingPadding()
            .testTag(TAG_QR_SCREEN),
    ) {
        IconButton(onClick = onClose, modifier = Modifier.align(Alignment.TopStart)) {
            Icon(Icons.Filled.Close, contentDescription = stringResource(R.string.share_qr_close), tint = colors.caption)
        }
        Column(
            modifier = Modifier
                .align(Alignment.Center)
                .widthIn(max = NailsTheme.spacing.qrMaxSize)
                .padding(NailsTheme.spacing.large),
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small),
        ) {
            Image(
                bitmap = bitmap,
                contentDescription = null,
                filterQuality = FilterQuality.None,
                modifier = Modifier
                    .fillMaxWidth()
                    .aspectRatio(1f)
                    .semantics { contentDescription = description }
                    .testTag(TAG_QR_IMAGE),
            )
            Text(
                text = share.qrCaption,
                style = MaterialTheme.typography.titleLarge,
                color = colors.caption,
                textAlign = TextAlign.Center,
            )
            Text(
                text = QrCodes.displayAddress(share.qrUrl),
                style = MaterialTheme.typography.bodyLarge,
                color = colors.address,
                textAlign = TextAlign.Center,
            )
        }
    }
}

/**
 * Full brightness and the screen kept on while composed, restored after. In the full-screen dialog of the scene
 * (`SceneMetadata.fullScreenDialog()`) it is the dialog's window — the top one, whose brightness the system uses;
 * elsewhere (tests, a plain screen) the activity's.
 */
@Composable
internal fun FullBrightness() {
    val view = LocalView.current
    DisposableEffect(view) {
        val window: Window? = (view.parent as? DialogWindowProvider)?.window ?: view.context.findActivity()?.window
        if (window == null) {
            onDispose { }
        } else {
            val before = window.attributes.screenBrightness
            window.attributes = window.attributes.apply { screenBrightness = WindowManager.LayoutParams.BRIGHTNESS_OVERRIDE_FULL }
            window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
            onDispose {
                window.attributes = window.attributes.apply { screenBrightness = before }
                window.clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
            }
        }
    }
}

private tailrec fun Context.findActivity(): Activity? = when (this) {
    is Activity -> this
    is ContextWrapper -> baseContext.findActivity()
    else -> null
}

internal const val TAG_QR_SCREEN = "share_qr_screen"
internal const val TAG_QR_IMAGE = "share_qr_image"
