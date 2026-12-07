package ua.nails.feature.settings

import android.content.Context
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.annotation.StringRes
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowRight
import androidx.compose.material.icons.filled.KeyboardArrowDown
import androidx.compose.material.icons.filled.KeyboardArrowUp
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.ListItem
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalResources
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.tooling.preview.Preview
import androidx.core.graphics.toColorInt
import androidx.core.net.toUri
import androidx.hilt.lifecycle.viewmodel.compose.hiltViewModel
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import coil3.compose.AsyncImage
import java.time.LocalDate
import java.time.ZoneId
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.emptyFlow
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.component.StateMessage
import ua.nails.core.designsystem.icon.NailsIcons
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AccentPreset
import ua.nails.core.model.Landing
import ua.nails.core.model.LandingBlock
import ua.nails.core.model.LandingContactKind
import ua.nails.core.model.LandingPhoto
import ua.nails.core.model.LandingPhotoSlot
import ua.nails.core.model.PhotoStatus
import ua.nails.core.ui.error.text
import ua.nails.core.ui.form.FormHint
import ua.nails.core.ui.form.FormSectionTitle
import ua.nails.core.ui.form.RadioRow
import ua.nails.core.ui.form.SwitchRow
import ua.nails.core.ui.format.UkFormats
import ua.nails.core.ui.navigation.LocalNavigator
import ua.nails.core.ui.navigation.ProfileKey
import ua.nails.core.ui.network.LocalNetworkStatus
import ua.nails.core.ui.network.OfflineBanner
import ua.nails.core.ui.tenant.LocalTenantUi

@Composable
fun LandingRoute(viewModel: LandingViewModel = hiltViewModel()) {
    val state by viewModel.state.collectAsStateWithLifecycle()
    val navigator = LocalNavigator.current
    val context = LocalContext.current
    LifecycleStartEffect(viewModel) {
        viewModel.onVisible()
        onStopOrDispose { viewModel.onHidden() }
    }
    LandingScreen(
        state = state,
        effects = viewModel.effects,
        actions = LandingActions(
            onBack = { navigator.goBack() },
            onRetry = viewModel::load,
            onOpenPage = { url -> context.openLink(url) },
            onOpenProfile = { navigator.navigate(ProfileKey) },
            onOpenPortfolio = { navigator.navigate(PortfolioKey) },
            onSlug = viewModel::onSlug,
            onSaveSlug = viewModel::saveSlug,
            onPickPhoto = viewModel::pickPhoto,
            onRemovePhoto = viewModel::removePhoto,
            onHeadline = viewModel::onHeadline,
            onAbout = viewModel::onAbout,
            onAccent = viewModel::onAccent,
            onBlock = viewModel::onBlock,
            onContactVisible = viewModel::onContactVisible,
            onMoveContact = viewModel::moveContact,
            onServiceVisible = viewModel::onServiceVisible,
            onMoveService = viewModel::moveService,
            onIndexable = viewModel::onIndexable,
            onSave = viewModel::save,
            onPublish = viewModel::publish,
        ),
    )
}

class LandingActions(
    val onBack: () -> Unit = {},
    val onRetry: () -> Unit = {},
    val onOpenPage: (String) -> Unit = {},
    val onOpenProfile: () -> Unit = {},
    val onOpenPortfolio: () -> Unit = {},
    val onSlug: (String) -> Unit = {},
    val onSaveSlug: () -> Unit = {},
    val onPickPhoto: (LandingPhotoSlot, String) -> Unit = { _, _ -> },
    val onRemovePhoto: (LandingPhotoSlot) -> Unit = {},
    val onHeadline: (String) -> Unit = {},
    val onAbout: (String) -> Unit = {},
    val onAccent: (String) -> Unit = {},
    val onBlock: (LandingBlock, Boolean) -> Unit = { _, _ -> },
    val onContactVisible: (LandingContactKind, Boolean) -> Unit = { _, _ -> },
    val onMoveContact: (LandingContactKind, Int) -> Unit = { _, _ -> },
    val onServiceVisible: (String, Boolean) -> Unit = { _, _ -> },
    val onMoveService: (String, Int) -> Unit = { _, _ -> },
    val onIndexable: (Boolean) -> Unit = {},
    val onSave: () -> Unit = {},
    val onPublish: () -> Unit = {},
)

/**
 * «Лендінг» (architecture 10.4, 11.7): the master's page from fixed blocks. One long form of standard rows; «Зберегти»
 * keeps the draft, «Опублікувати» makes it the page. A studio master only sees it.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun LandingScreen(state: LandingUiState, effects: Flow<LandingEffect> = emptyFlow(), actions: LandingActions = LandingActions()) {
    val snackbars = remember { SnackbarHostState() }
    val resources = LocalResources.current
    val network = LocalNetworkStatus.current
    val canChange = LocalTenantUi.current.isOwner
    val enabled = canChange && network.canEdit
    LaunchedEffect(effects) {
        effects.collect { effect ->
            val text = when (effect) {
                LandingEffect.Saved -> resources.getString(R.string.landing_saved)
                LandingEffect.Published -> resources.getString(R.string.landing_published)
                LandingEffect.SlugSaved -> resources.getString(R.string.landing_slug_saved)
                LandingEffect.PhotoTooSmall -> resources.getString(R.string.photo_too_small)
                LandingEffect.PhotoUnreadable -> resources.getString(R.string.photo_unreadable)
                is LandingEffect.ShowError -> resources.getString(effect.error.message)
                is LandingEffect.ShowText -> effect.text
            }
            snackbars.showSnackbar(text)
        }
    }
    Scaffold(
        topBar = {
            TopAppBar(
                navigationIcon = {
                    IconButton(onClick = actions.onBack) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = stringResource(R.string.back)) }
                },
                title = { Text(stringResource(R.string.landing_title)) },
                actions = {
                    state.landing?.let { landing ->
                        TextButton(onClick = { actions.onOpenPage(landing.url) }, modifier = Modifier.testTag(TAG_LANDING_OPEN)) {
                            Text(stringResource(R.string.landing_open))
                        }
                    }
                },
            )
        },
        bottomBar = {
            if (canChange && state.landing != null) {
                Surface(color = MaterialTheme.colorScheme.surfaceContainer) {
                    Row(
                        horizontalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small),
                        modifier = Modifier
                            .fillMaxWidth()
                            .padding(NailsTheme.spacing.medium),
                    ) {
                        OutlinedButton(
                            onClick = actions.onSave,
                            enabled = enabled && state.hasUnsavedEdits && !state.isBusy,
                            modifier = Modifier
                                .weight(1f)
                                .testTag(TAG_LANDING_SAVE),
                        ) { if (state.isSaving) ButtonProgress() else Text(stringResource(R.string.landing_save)) }
                        Button(
                            onClick = actions.onPublish,
                            enabled = enabled && state.canPublish,
                            modifier = Modifier
                                .weight(1f)
                                .testTag(TAG_LANDING_PUBLISH),
                        ) { if (state.isPublishing) ButtonProgress() else Text(stringResource(R.string.landing_publish)) }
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
            val landing = state.landing
            val draft = state.draft
            when {
                state.isLoading -> Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) { CircularProgressIndicator() }
                state.loadError != null -> StateMessage(text = state.loadError.text(), actionLabel = stringResource(R.string.share_retry), onAction = actions.onRetry)
                landing != null && draft != null -> LandingForm(state, landing, actions, enabled, canChange)
            }
        }
    }
}

@Composable
private fun LandingForm(state: LandingUiState, landing: Landing, actions: LandingActions, enabled: Boolean, canChange: Boolean) {
    val draft = checkNotNull(state.draft)
    val spacing = NailsTheme.spacing
    val row = Modifier
        .widthIn(max = spacing.formMaxWidth)
        .padding(horizontal = spacing.medium)
    LazyColumn(Modifier.fillMaxSize().testTag(TAG_LANDING_LIST)) {
        item { PublicationState(landing, state.hasUnsavedEdits) }
        if (!canChange) item { FormHint(stringResource(R.string.landing_owner_only), row) }

        item { FormSectionTitle(stringResource(R.string.landing_address_section), row) }
        item {
            Column(row) {
                OutlinedTextField(
                    value = state.slug,
                    onValueChange = actions.onSlug,
                    label = { Text(stringResource(R.string.landing_slug)) },
                    prefix = { Text(landing.url.removeSuffix(state.profile?.slug.orEmpty()).substringAfter("://")) },
                    isError = state.fieldErrors[LandingField.Slug] != null,
                    supportingText = { Text(state.fieldErrors[LandingField.Slug] ?: stringResource(R.string.landing_slug_hint)) },
                    singleLine = true,
                    enabled = enabled,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri, autoCorrectEnabled = false),
                    modifier = Modifier.fillMaxWidth().testTag(TAG_LANDING_SLUG),
                )
                if (state.slugChanged) {
                    TextButton(onClick = actions.onSaveSlug, enabled = enabled && !state.isSavingSlug, modifier = Modifier.testTag(TAG_LANDING_SLUG_SAVE)) {
                        if (state.isSavingSlug) ButtonProgress() else Text(stringResource(R.string.landing_slug_save))
                    }
                }
            }
        }

        item { FormSectionTitle(stringResource(R.string.landing_photos_section), row) }
        item { PhotoRow(LandingPhotoSlot.Hero, R.string.landing_hero, R.string.landing_hero_hint, landing.hero, state, actions, enabled) }
        item { PhotoRow(LandingPhotoSlot.Avatar, R.string.landing_avatar, R.string.landing_avatar_hint, landing.avatar, state, actions, enabled) }
        item {
            ListItem(
                modifier = Modifier.clickable(onClick = actions.onOpenPortfolio).testTag(TAG_LANDING_PORTFOLIO),
                leadingContent = { Icon(NailsIcons.Image, contentDescription = null) },
                supportingContent = { Text(stringResource(R.string.landing_portfolio_hint)) },
                trailingContent = { Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = null) },
            ) { Text(stringResource(R.string.portfolio_title)) }
        }

        item { FormSectionTitle(stringResource(R.string.landing_texts_section), row) }
        item {
            Column(row, verticalArrangement = Arrangement.spacedBy(spacing.small)) {
                OutlinedTextField(
                    value = draft.headline.orEmpty(),
                    onValueChange = actions.onHeadline,
                    label = { Text(stringResource(R.string.landing_headline)) },
                    isError = state.fieldErrors[LandingField.Headline] != null,
                    supportingText = {
                        Text(state.fieldErrors[LandingField.Headline] ?: stringResource(R.string.landing_headline_hint, draft.headline.orEmpty().length, LandingUiState.HEADLINE_MAX))
                    },
                    singleLine = true,
                    enabled = enabled,
                    keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Sentences),
                    modifier = Modifier.fillMaxWidth().testTag(TAG_LANDING_HEADLINE),
                )
                OutlinedTextField(
                    value = draft.about.orEmpty(),
                    onValueChange = actions.onAbout,
                    label = { Text(stringResource(R.string.landing_about)) },
                    isError = state.fieldErrors[LandingField.About] != null,
                    supportingText = {
                        Text(state.fieldErrors[LandingField.About] ?: stringResource(R.string.landing_about_hint, draft.about.orEmpty().length, LandingUiState.ABOUT_MAX))
                    },
                    minLines = 4,
                    enabled = enabled,
                    keyboardOptions = KeyboardOptions(capitalization = KeyboardCapitalization.Sentences),
                    modifier = Modifier.fillMaxWidth().testTag(TAG_LANDING_ABOUT),
                )
            }
        }

        item { FormSectionTitle(stringResource(R.string.landing_accent_section), row) }
        val presets = landing.accentPresets
        itemsIndexed(presets, key = { _, preset -> "accent-${preset.key}" }) { _, preset ->
            RadioRow(
                title = stringResource(accentLabel(preset.key)),
                selected = draft.accentColor == preset.key,
                onSelect = { actions.onAccent(preset.key) },
                enabled = enabled,
                modifier = row.testTag(TAG_ACCENT_PREFIX + preset.key),
                leading = { Swatch(preset) },
            )
        }
        if (presets.none { it.key == draft.accentColor }) {
            item {
                // A custom color set elsewhere (web admin later): kept until a preset is chosen.
                RadioRow(title = stringResource(R.string.accent_custom, draft.accentColor), selected = true, onSelect = {}, enabled = false, modifier = row)
            }
        }
        state.fieldErrors[LandingField.Accent]?.let { error -> item { Text(error, color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall, modifier = row) } }
        item { FormHint(stringResource(R.string.landing_accent_hint), row) }

        item { FormSectionTitle(stringResource(R.string.landing_blocks_section), row) }
        LandingBlock.entries.forEach { block ->
            item(key = "block-${block.apiValue}") {
                SwitchRow(
                    title = stringResource(block.label()),
                    checked = draft.isShown(block),
                    onCheckedChange = { actions.onBlock(block, it) },
                    enabled = enabled,
                    modifier = row.testTag(TAG_BLOCK_PREFIX + block.apiValue),
                )
            }
        }

        item { FormSectionTitle(stringResource(R.string.landing_contacts_section), row) }
        itemsIndexed(draft.contacts, key = { _, contact -> "contact-${contact.kind.apiValue}" }) { index, contact ->
            OrderedSwitchRow(
                title = stringResource(contact.kind.label()),
                subtitle = if (contact.filled) null else stringResource(R.string.landing_contact_unfilled),
                checked = contact.visible,
                onCheckedChange = { actions.onContactVisible(contact.kind, it) },
                canMoveUp = index > 0,
                canMoveDown = index < draft.contacts.lastIndex,
                onMove = { actions.onMoveContact(contact.kind, it) },
                enabled = enabled,
                tag = TAG_CONTACT_PREFIX + contact.kind.apiValue,
            )
        }
        if (draft.contacts.any { !it.filled && it.kind != LandingContactKind.Telegram }) {
            item {
                TextButton(onClick = actions.onOpenProfile, modifier = row.testTag(TAG_LANDING_FILL_PROFILE)) { Text(stringResource(R.string.landing_fill_profile)) }
            }
        }

        item { FormSectionTitle(stringResource(R.string.landing_services_section), row) }
        if (draft.services.isEmpty()) item { FormHint(stringResource(R.string.landing_services_empty), row) }
        itemsIndexed(draft.services, key = { _, service -> "service-${service.serviceId}" }) { index, service ->
            OrderedSwitchRow(
                title = service.name,
                subtitle = null,
                checked = service.visible,
                onCheckedChange = { actions.onServiceVisible(service.serviceId, it) },
                canMoveUp = index > 0,
                canMoveDown = index < draft.services.lastIndex,
                onMove = { actions.onMoveService(service.serviceId, it) },
                enabled = enabled,
                tag = TAG_SERVICE_PREFIX + service.serviceId,
            )
        }
        item { FormHint(stringResource(R.string.landing_services_hint), row) }

        item { FormSectionTitle(stringResource(R.string.landing_search_section), row) }
        item {
            SwitchRow(
                title = stringResource(R.string.landing_indexable),
                subtitle = stringResource(R.string.landing_indexable_hint),
                checked = draft.indexable,
                onCheckedChange = actions.onIndexable,
                enabled = enabled,
                modifier = row.testTag(TAG_LANDING_INDEXABLE),
            )
        }
    }
}

@Composable
private fun PublicationState(landing: Landing, hasUnsavedEdits: Boolean) {
    val published = landing.publishedAt
    val zone = ZoneId.systemDefault()
    ListItem(
        modifier = Modifier.testTag(TAG_LANDING_STATE),
        overlineContent = { Text(landing.url.substringAfter("://")) },
        supportingContent = {
            Text(
                stringResource(
                    when {
                        hasUnsavedEdits -> R.string.landing_state_unsaved
                        published == null -> R.string.landing_state_default
                        landing.hasUnpublishedChanges -> R.string.landing_state_unpublished
                        else -> R.string.landing_state_up_to_date
                    },
                ),
            )
        },
    ) {
        Text(
            if (published == null) {
                stringResource(R.string.landing_not_published)
            } else {
                val local = published.atZoneSameInstant(zone)
                stringResource(R.string.landing_published_at, UkFormats.dayMonth(local.toLocalDate(), LocalDate.now(zone)), UkFormats.time(local))
            },
        )
    }
}

@Composable
private fun PhotoRow(
    slot: LandingPhotoSlot,
    @StringRes title: Int,
    @StringRes hint: Int,
    photo: LandingPhoto?,
    state: LandingUiState,
    actions: LandingActions,
    enabled: Boolean,
) {
    val picker = rememberLauncherForActivityResult(ActivityResultContracts.PickVisualMedia()) { uri ->
        if (uri != null) actions.onPickPhoto(slot, uri.toString())
    }
    val busy = slot in state.photoBusy
    ListItem(
        modifier = Modifier.testTag(TAG_PHOTO_PREFIX + slot.apiValue),
        leadingContent = { PhotoThumbnail(photo?.thumbnailUrl, busy || photo?.status == PhotoStatus.Processing) },
        supportingContent = {
            Column {
                Text(
                    when {
                        busy -> stringResource(R.string.photo_uploading)
                        photo == null -> stringResource(hint)
                        photo.status == PhotoStatus.Processing -> stringResource(R.string.photo_processing)
                        photo.status == PhotoStatus.Failed -> stringResource(R.string.photo_failed)
                        else -> stringResource(R.string.photo_ready)
                    },
                )
                Row {
                    TextButton(
                        onClick = { picker.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly)) },
                        enabled = enabled && !busy,
                        modifier = Modifier.testTag(TAG_PHOTO_PICK_PREFIX + slot.apiValue),
                    ) { Text(stringResource(if (photo == null) R.string.photo_add else R.string.photo_replace)) }
                    if (photo != null) {
                        TextButton(
                            onClick = { actions.onRemovePhoto(slot) },
                            enabled = enabled && !busy,
                            modifier = Modifier.testTag(TAG_PHOTO_REMOVE_PREFIX + slot.apiValue),
                        ) { Text(stringResource(R.string.photo_remove)) }
                    }
                }
            }
        },
    ) { Text(stringResource(title)) }
}

/** A photo from its public address (no token goes there), an icon until there is one. */
@Composable
internal fun PhotoThumbnail(url: String?, busy: Boolean) {
    val size = NailsTheme.spacing.thumbnailSize
    Box(
        contentAlignment = Alignment.Center,
        modifier = Modifier
            .size(size)
            .clip(MaterialTheme.shapes.small)
            .background(MaterialTheme.colorScheme.surfaceContainerHighest),
    ) {
        when {
            busy -> CircularProgressIndicator()
            url != null -> AsyncImage(model = url, contentDescription = null, contentScale = ContentScale.Crop, modifier = Modifier.size(size))
            else -> Icon(NailsIcons.Image, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
}

@Composable
private fun OrderedSwitchRow(
    title: String,
    subtitle: String?,
    checked: Boolean,
    onCheckedChange: (Boolean) -> Unit,
    canMoveUp: Boolean,
    canMoveDown: Boolean,
    onMove: (Int) -> Unit,
    enabled: Boolean,
    tag: String,
) {
    ListItem(
        modifier = Modifier.testTag(tag),
        supportingContent = subtitle?.let { { Text(it) } },
        trailingContent = {
            Row(verticalAlignment = Alignment.CenterVertically) {
                IconButton(onClick = { onMove(-1) }, enabled = enabled && canMoveUp) {
                    Icon(Icons.Filled.KeyboardArrowUp, contentDescription = stringResource(R.string.move_up))
                }
                IconButton(onClick = { onMove(1) }, enabled = enabled && canMoveDown) {
                    Icon(Icons.Filled.KeyboardArrowDown, contentDescription = stringResource(R.string.move_down))
                }
                Switch(checked = checked, onCheckedChange = onCheckedChange, enabled = enabled, modifier = Modifier.testTag("$tag$SWITCH_SUFFIX"))
            }
        },
    ) { Text(title) }
}

/** A sample of the accent: the color itself comes from the server's preset, not from the app's theme. */
@Composable
private fun Swatch(preset: AccentPreset) {
    val color = remember(preset.color) { parseHexColor(preset.color) }
    Box(
        Modifier
            .size(NailsTheme.spacing.swatchSize)
            .background(color ?: MaterialTheme.colorScheme.outline, CircleShape),
    )
}

/** `#rrggbb` of the server; null for anything else. */
internal fun parseHexColor(hex: String): Color? {
    if (!HEX.matches(hex)) return null
    return Color(hex.toColorInt())
}

private val HEX = Regex("^#[0-9a-fA-F]{6}$")

@StringRes
private fun accentLabel(key: String): Int = when (key) {
    "violet" -> R.string.accent_violet
    "plum" -> R.string.accent_plum
    "pink" -> R.string.accent_pink
    "raspberry" -> R.string.accent_raspberry
    "terracotta" -> R.string.accent_terracotta
    "green" -> R.string.accent_green
    "teal" -> R.string.accent_teal
    "blue" -> R.string.accent_blue
    else -> R.string.accent_other
}

@StringRes
private fun LandingBlock.label(): Int = when (this) {
    LandingBlock.About -> R.string.landing_block_about
    LandingBlock.Services -> R.string.landing_block_services
    LandingBlock.Portfolio -> R.string.landing_block_portfolio
    LandingBlock.Contacts -> R.string.landing_block_contacts
}

@StringRes
private fun LandingContactKind.label(): Int = when (this) {
    LandingContactKind.Phone -> R.string.landing_contact_phone
    LandingContactKind.Address -> R.string.landing_contact_address
    LandingContactKind.Instagram -> R.string.landing_contact_instagram
    LandingContactKind.Telegram -> R.string.landing_contact_telegram
    LandingContactKind.Viber -> R.string.landing_contact_viber
}

/** Opens a link in the browser or the app that handles it. */
private fun Context.openLink(url: String) {
    try {
        startActivity(android.content.Intent(android.content.Intent.ACTION_VIEW, url.toUri()).addFlags(android.content.Intent.FLAG_ACTIVITY_NEW_TASK))
    } catch (_: android.content.ActivityNotFoundException) {
        // No browser at all: nothing sensible to open.
    }
}

const val TAG_LANDING_LIST = "landing_list"
const val TAG_LANDING_STATE = "landing_state"
const val TAG_LANDING_OPEN = "landing_open"
const val TAG_LANDING_SAVE = "landing_save"
const val TAG_LANDING_PUBLISH = "landing_publish"
const val TAG_LANDING_SLUG = "landing_slug"
const val TAG_LANDING_SLUG_SAVE = "landing_slug_save"
const val TAG_LANDING_HEADLINE = "landing_headline"
const val TAG_LANDING_ABOUT = "landing_about"
const val TAG_LANDING_PORTFOLIO = "landing_portfolio"
const val TAG_LANDING_INDEXABLE = "landing_indexable"
const val TAG_LANDING_FILL_PROFILE = "landing_fill_profile"
const val TAG_ACCENT_PREFIX = "landing_accent_"
const val TAG_BLOCK_PREFIX = "landing_block_"
const val TAG_CONTACT_PREFIX = "landing_contact_"
const val TAG_SERVICE_PREFIX = "landing_service_"
const val TAG_PHOTO_PREFIX = "landing_photo_"
const val TAG_PHOTO_PICK_PREFIX = "landing_photo_pick_"
const val TAG_PHOTO_REMOVE_PREFIX = "landing_photo_remove_"
const val SWITCH_SUFFIX = "_switch"

@Preview(showBackground = true)
@Composable
private fun LandingScreenPreview() {
    NailsTheme {
        val landing = Landing(
            url = "https://example.ua/demo",
            draft = ua.nails.core.model.LandingDraft("violet", "Манікюр на Подолі", null, emptyList(), emptyList(), emptyMap(), true),
            accentPresets = listOf(AccentPreset("violet", "#7b5bd6"), AccentPreset("teal", "#0e7c7b")),
            hero = null,
            avatar = null,
            publishedAt = null,
            hasUnpublishedChanges = false,
            version = 1,
        )
        LandingScreen(state = LandingUiState(landing = landing, draft = landing.draft, isLoading = false, slug = "demo"))
    }
}
