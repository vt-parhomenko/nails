package ua.nails.feature.agent

import android.content.ActivityNotFoundException
import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import android.os.Build
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.padding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.Send
import androidx.compose.material.icons.filled.Call
import androidx.compose.material.icons.filled.Close
import androidx.compose.material.icons.filled.Share
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.FilledTonalButton
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextOverflow
import androidx.core.net.toUri
import kotlinx.coroutines.delay
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.CardBlock
import ua.nails.core.model.CardBlock.ContactAction.Companion.ACTION_CALL
import ua.nails.core.model.CardBlock.ContactAction.Companion.ACTION_COPY
import ua.nails.core.model.CardBlock.ContactAction.Companion.ACTION_SHARE
import ua.nails.core.model.CardBlock.ContactAction.Companion.ACTION_SMS

/**
 * A client of the stage 1 broadcast (architecture 8.5.7, scenario 5): stage 1 has no channels, so the master tells her
 * herself — «SMS зі свого телефона» opens her SMS app with the number and the text already written for this client,
 * «Зателефонувати» — the dialer with the number, «Поділитися» — any messenger with the text, «Скопіювати текст». While
 * the plan is open, «Прибрати зі списку» takes the client off it.
 */
@Composable
internal fun ContactActionView(block: CardBlock.ContactAction, showActions: Boolean, removable: Boolean, onRemove: () -> Unit) {
    val spacing = NailsTheme.spacing
    val context = LocalContext.current
    var copied by remember(block.clientId) { mutableStateOf(false) }
    LaunchedEffect(copied) {
        if (copied) {
            delay(COPIED_MS)
            copied = false
        }
    }
    Column(verticalArrangement = Arrangement.spacedBy(spacing.extraSmall), modifier = Modifier.testTag(TAG_CONTACT_PREFIX + block.clientId)) {
        Text(block.label, style = MaterialTheme.typography.titleSmall)
        if (block.text.isNotBlank()) {
            Text(
                block.text,
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                maxLines = 2,
                overflow = TextOverflow.Ellipsis,
            )
        }
        FlowRow(horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
            val phone = block.phone
            if (showActions && ACTION_SMS in block.actions && phone != null) {
                FilledTonalButton(
                    onClick = { context.startOr(smsIntent(phone, block.smsBody)) { context.startActivity(shareIntent(block.smsBody)) } },
                    contentPadding = ButtonDefaults.ButtonWithIconContentPadding,
                    modifier = Modifier.testTag(TAG_CONTACT_SMS),
                ) {
                    Icon(Icons.AutoMirrored.Filled.Send, contentDescription = null, modifier = Modifier.padding(end = spacing.small))
                    Text(stringResource(R.string.agent_contact_sms))
                }
            }
            if (showActions && ACTION_CALL in block.actions && phone != null) {
                OutlinedButton(
                    onClick = { context.startOr(dialIntent(phone)) {} },
                    contentPadding = ButtonDefaults.ButtonWithIconContentPadding,
                    modifier = Modifier.testTag(TAG_CONTACT_CALL),
                ) {
                    Icon(Icons.Filled.Call, contentDescription = null, modifier = Modifier.padding(end = spacing.small))
                    Text(stringResource(R.string.agent_contact_call))
                }
            }
            if (showActions && ACTION_SHARE in block.actions) {
                OutlinedButton(
                    onClick = { context.startOr(shareIntent(block.text)) {} },
                    contentPadding = ButtonDefaults.ButtonWithIconContentPadding,
                    modifier = Modifier.testTag(TAG_CONTACT_SHARE),
                ) {
                    Icon(Icons.Filled.Share, contentDescription = null, modifier = Modifier.padding(end = spacing.small))
                    Text(stringResource(R.string.agent_contact_share))
                }
            }
            if (showActions && ACTION_COPY in block.actions) {
                TextButton(
                    onClick = { copied = context.copyText(block.label, block.text) },
                    modifier = Modifier.testTag(TAG_CONTACT_COPY),
                ) { Text(stringResource(if (copied) R.string.agent_contact_copied else R.string.agent_contact_copy)) }
            }
            if (removable) {
                TextButton(onClick = onRemove, modifier = Modifier.testTag(TAG_CONTACT_REMOVE)) {
                    Icon(Icons.Filled.Close, contentDescription = null, modifier = Modifier.padding(end = spacing.small))
                    Text(stringResource(R.string.agent_contact_remove))
                }
            }
        }
    }
}

/** The SMS app with the number and the text ready: `ACTION_SENDTO smsto:` with `sms_body`. */
internal fun smsIntent(phone: String, body: String): Intent =
    Intent(Intent.ACTION_SENDTO, "smsto:$phone".toUri()).putExtra(EXTRA_SMS_BODY, body)

/** The dialer with the number (no call permission needed: the master presses the call button herself). */
internal fun dialIntent(phone: String): Intent = Intent(Intent.ACTION_DIAL, "tel:$phone".toUri())

/** The system share menu with the text. */
internal fun shareIntent(text: String): Intent =
    Intent.createChooser(Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, text), null)

private fun Context.startOr(intent: Intent, fallback: () -> Unit) {
    try {
        startActivity(intent)
    } catch (_: ActivityNotFoundException) {
        // A tablet without SMS: the text still goes through any messenger.
        fallback()
    }
}

/** Returns true below Android 13: there the system does not confirm copying, so the button says it itself. */
private fun Context.copyText(label: String, text: String): Boolean {
    getSystemService(ClipboardManager::class.java).setPrimaryClip(ClipData.newPlainText(label, text))
    return Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU
}

/** The extra SMS apps read the text from (`sms_body`, not in the SDK constants). */
private const val EXTRA_SMS_BODY = "sms_body"
private const val COPIED_MS = 2_000L

internal const val TAG_CONTACT_PREFIX = "agent_contact_"
internal const val TAG_CONTACT_SMS = "agent_contact_sms"
internal const val TAG_CONTACT_CALL = "agent_contact_call"
internal const val TAG_CONTACT_SHARE = "agent_contact_share"
internal const val TAG_CONTACT_COPY = "agent_contact_copy"
internal const val TAG_CONTACT_REMOVE = "agent_contact_remove"
