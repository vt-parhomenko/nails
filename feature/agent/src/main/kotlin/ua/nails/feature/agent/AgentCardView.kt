package ua.nails.feature.agent

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.CheckCircle
import androidx.compose.material.icons.filled.Info
import androidx.compose.material.icons.filled.Star
import androidx.compose.material.icons.filled.Warning
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedCard
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.SegmentedButton
import androidx.compose.material3.SegmentedButtonDefaults
import androidx.compose.material3.SingleChoiceSegmentedButtonRow
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.produceState
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextDecoration
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import kotlinx.coroutines.delay
import ua.nails.core.data.agent.PlanAction
import ua.nails.core.data.agent.PlanProblem
import ua.nails.core.designsystem.component.ButtonProgress
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AgentCard
import ua.nails.core.model.AgentPlan
import ua.nails.core.model.CardBlock
import ua.nails.core.model.CardItem
import ua.nails.core.model.CardSlot
import ua.nails.core.model.PlanEdit
import ua.nails.core.network.ApiError
import ua.nails.core.ui.form.RadioRow
import ua.nails.core.ui.form.SwitchRow
import ua.nails.core.ui.format.UkFormats

/** What the master can do with a card (plan 1.6.3); the defaults do nothing (previews, a card that only explains). */
internal class CardCallbacks(
    /** A choice, another time, a switch, a text, a client off the list: one PATCH of item [seq][CardItem.seq]. */
    val onEdit: (seq: Int, edit: PlanEdit) -> Unit = { _, _ -> },
    val onConfirm: () -> Unit = {},
    val onReject: () -> Unit = {},
    /** «Відкотити» an executed plan (after the master agreed in a dialog). */
    val onUndo: () -> Unit = {},
    /** A free time of an answer card: book it by hand (the new appointment form with that time). */
    val onBook: (CardBlock.SlotChips, CardSlot) -> Unit = { _, _ -> },
)

/** A plan card's plan and what is going on with it. */
internal data class PlanCardState(
    val plan: AgentPlan,
    val action: PlanAction? = null,
    val problem: PlanProblem? = null,
)

/**
 * A card of `card_schema: 1` (architecture 8.5.4, 8.15; plan 1.6.3) with standard components: the title, warnings over
 * the items, then every item — what will be done, with whom, when — with its blocks. A plan card ([plan]) can be changed
 * while it is open (a client to choose, another free time, a day switched off, the text for the clients, a client off
 * the list); under it «Підтвердити» / «Відхилити», and after the execution «Відкотити». Nothing changes in the schedule
 * before «Підтвердити». A block of a newer server is shown as its `fallback_text`.
 */
@Composable
internal fun AgentCardView(
    card: AgentCard,
    modifier: Modifier = Modifier,
    plan: PlanCardState? = null,
    isOnline: Boolean = true,
    callbacks: CardCallbacks = CardCallbacks(),
    now: () -> Instant = Instant::now,
) {
    val spacing = NailsTheme.spacing
    val expired = plan != null && rememberExpired(plan.plan, now)
    val open = plan != null && plan.plan.isOpen && !expired
    // Edits only on an open plan, one action at a time, online; the rest of the card stays readable.
    val editable = open && plan.action == null && isOnline
    // Manual actions for clients make sense while the plan waits or after it was done, not after it was dropped.
    val contacts = plan == null || open || plan.plan.isExecuted
    OutlinedCard(modifier = modifier.fillMaxWidth().testTag(TAG_CARD)) {
        if (plan?.action == PlanAction.Edit) LinearProgressIndicator(Modifier.fillMaxWidth().testTag(TAG_PLAN_UPDATING))
        Column(modifier = Modifier.padding(spacing.medium), verticalArrangement = Arrangement.spacedBy(spacing.small)) {
            card.title?.let { Text(it, style = MaterialTheme.typography.titleMedium, modifier = Modifier.testTag(TAG_CARD_TITLE)) }
            card.notices.forEach { NoticeView(it) }
            card.blocks.forEach { block ->
                BlockView(block, seq = null, editable = false, contacts = contacts, muted = false, callbacks = callbacks)
            }
            card.items.forEachIndexed { index, item ->
                if (index > 0 || card.title != null || card.notices.isNotEmpty()) HorizontalDivider()
                ItemView(item, planStatus = plan?.plan?.status, editable = editable, contacts = contacts, callbacks = callbacks)
            }
            if (card.hasUnknownBlocks()) {
                Text(
                    stringResource(R.string.agent_card_unknown),
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            if (plan != null) PlanFooter(card, plan, expired = expired, isOnline = isOnline, callbacks = callbacks)
        }
    }
}

/** True once the plan is past its `expires_at` (15 minutes): the server would only answer `plan_expired`. */
@Composable
private fun rememberExpired(plan: AgentPlan, now: () -> Instant): Boolean {
    val expiresAt = plan.card.expiresAt?.toInstant()
    val expired by produceState(initialValue = plan.isExpiredAt(now()), plan.id, plan.status, expiresAt) {
        if (value || !plan.isOpen || expiresAt == null) return@produceState
        delay(Duration.between(now(), expiresAt).toMillis().coerceAtLeast(0) + 1)
        value = plan.isExpiredAt(now())
    }
    return expired
}

@Composable
private fun ItemView(item: CardItem, planStatus: String?, editable: Boolean, contacts: Boolean, callbacks: CardCallbacks) {
    val spacing = NailsTheme.spacing
    val muted = !item.enabled
    Column(verticalArrangement = Arrangement.spacedBy(spacing.extraSmall), modifier = Modifier.testTag(TAG_ITEM_PREFIX + item.seq)) {
        ItemStatus(item, planStatus)
        item.blocks.forEach { block ->
            BlockView(block, seq = item.seq, editable = editable, contacts = contacts, muted = muted, callbacks = callbacks)
        }
    }
}

/** A word on the item where it matters: a choice to make, a conflict, switched off; after the execution — its outcome. */
@Composable
private fun ItemStatus(item: CardItem, planStatus: String?) {
    val executed = planStatus == AgentPlan.EXECUTED || planStatus == AgentPlan.PARTIALLY_EXECUTED || planStatus == AgentPlan.REVERTED
    val colors = MaterialTheme.colorScheme
    val (icon, text, color) = when {
        executed && item.execStatus == CardItem.EXEC_EXECUTED -> Triple(Icons.Filled.CheckCircle, R.string.agent_item_executed, colors.primary)
        executed && item.execStatus == CardItem.EXEC_FAILED -> Triple(Icons.Filled.Warning, R.string.agent_item_failed, colors.error)
        executed && item.execStatus == CardItem.EXEC_SKIPPED -> Triple(Icons.Filled.Info, R.string.agent_item_skipped, colors.onSurfaceVariant)
        executed -> return
        planStatus != AgentPlan.PROPOSED -> return
        !item.enabled -> Triple(Icons.Filled.Info, R.string.agent_item_off, colors.onSurfaceVariant)
        item.needsInput -> Triple(Icons.Filled.Info, R.string.agent_item_needs_input, colors.error)
        item.isConflict -> Triple(Icons.Filled.Warning, R.string.agent_item_conflict, colors.error)
        else -> return
    }
    IconLine(icon, stringResource(text), color, style = MaterialTheme.typography.labelLarge, modifier = Modifier.testTag(TAG_ITEM_STATUS))
}

@Composable
private fun BlockView(block: CardBlock, seq: Int?, editable: Boolean, contacts: Boolean, muted: Boolean, callbacks: CardCallbacks) {
    val color = if (muted) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface
    val edit: (PlanEdit) -> Unit = { change -> seq?.let { callbacks.onEdit(it, change) } }
    when (block) {
        is CardBlock.Header -> Text(block.text, style = MaterialTheme.typography.titleSmall, color = color)
        is CardBlock.Lines -> Column {
            block.lines.forEach { Text(it, style = MaterialTheme.typography.bodyMedium, color = color) }
        }
        is CardBlock.DiffRow -> DiffRowView(block, color)
        is CardBlock.Toggle -> ToggleView(block, enabled = editable && seq != null, onChange = { edit(PlanEdit.Toggle(block.key, it)) })
        is CardBlock.Choice -> ChoiceView(block, enabled = editable && seq != null, onSelect = { edit(PlanEdit.Select(block.key, it)) })
        is CardBlock.SlotChips -> SlotChipsView(
            block,
            enabled = if (block.key != null) editable && seq != null else true,
            onSlot = { slot ->
                val key = block.key
                if (key != null) edit(PlanEdit.Select(key, slot.start)) else callbacks.onBook(block, slot)
            },
        )
        is CardBlock.TextEditable -> TextEditableView(block, editable = editable && seq != null, onSave = { key, text -> edit(PlanEdit.Edit(key, text)) })
        is CardBlock.Warning -> IconLine(Icons.Filled.Warning, block.text, MaterialTheme.colorScheme.onSurface, iconTint = MaterialTheme.colorScheme.error)
        is CardBlock.ContactAction -> ContactActionView(
            block,
            showActions = contacts,
            removable = editable && seq != null && block.key != null,
            onRemove = { block.key?.let { key -> edit(PlanEdit.Exclude(key, block.clientId)) } },
        )
        is CardBlock.Other -> if (block.fallbackText.isNotBlank()) {
            Text(block.fallbackText, style = MaterialTheme.typography.bodyMedium, color = color)
        }
    }
}

/** A warning about a client's text that looks like a command for the assistant (plan 1.5.8): stands out above the items. */
@Composable
private fun NoticeView(block: CardBlock) {
    val spacing = NailsTheme.spacing
    Surface(color = MaterialTheme.colorScheme.errorContainer, shape = MaterialTheme.shapes.small, modifier = Modifier.fillMaxWidth()) {
        Row(
            horizontalArrangement = Arrangement.spacedBy(spacing.small),
            modifier = Modifier.padding(spacing.small),
        ) {
            Icon(Icons.Filled.Warning, contentDescription = null, tint = MaterialTheme.colorScheme.onErrorContainer, modifier = Modifier.size(spacing.gridIconSize))
            Text(
                (block as? CardBlock.Warning)?.text ?: block.fallbackText,
                style = MaterialTheme.typography.bodyMedium,
                color = MaterialTheme.colorScheme.onErrorContainer,
            )
        }
    }
}

/** «Вт, 15 грудня» over «09:00–18:00 → вихідний»: what was crossed out, what will be in bold. */
@Composable
private fun DiffRowView(block: CardBlock.DiffRow, color: Color) {
    val spacing = NailsTheme.spacing
    val description = stringResource(R.string.agent_diff_description, block.label, block.before, block.after)
    Column(modifier = Modifier.semantics(mergeDescendants = true) { contentDescription = description }) {
        Text(block.label, style = MaterialTheme.typography.titleSmall, color = color)
        FlowRow(horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
            if (block.before.isNotBlank()) {
                Text(
                    block.before,
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    textDecoration = TextDecoration.LineThrough,
                )
                Text("→", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            Text(block.after, style = MaterialTheme.typography.bodyMedium, fontWeight = FontWeight.Bold, color = color)
        }
    }
}

@Composable
private fun ToggleView(block: CardBlock.Toggle, enabled: Boolean, onChange: (Boolean) -> Unit) {
    SwitchRow(
        title = block.label,
        checked = block.value,
        onCheckedChange = onChange,
        enabled = enabled,
        modifier = Modifier.testTag(TAG_TOGGLE_PREFIX + block.key),
    )
}

/** «Хто саме «Надя»?»: the candidates with their last visit and the phone's last digits. */
@Composable
private fun ChoiceView(block: CardBlock.Choice, enabled: Boolean, onSelect: (String) -> Unit) {
    Column(modifier = Modifier.testTag(TAG_CHOICE_PREFIX + block.key)) {
        Text(block.label, style = MaterialTheme.typography.titleSmall)
        block.options.forEach { option ->
            RadioRow(
                title = option.label,
                subtitle = option.hint,
                selected = option.value == block.selected,
                enabled = enabled,
                onSelect = { if (option.value != block.selected) onSelect(option.value) },
                modifier = Modifier.testTag(TAG_OPTION_PREFIX + option.value),
            )
        }
    }
}

/**
 * Free times as chips (★ — clients see this time too). A chip of another day than the block's says its day. In a plan
 * a tap picks that time instead; in an answer it opens a new appointment at that time.
 */
@Composable
private fun SlotChipsView(block: CardBlock.SlotChips, enabled: Boolean, onSlot: (CardSlot) -> Unit) {
    val spacing = NailsTheme.spacing
    Column(verticalArrangement = Arrangement.spacedBy(spacing.extraSmall), modifier = Modifier.testTag(TAG_SLOTS)) {
        if (block.label.isNotBlank()) Text(block.label, style = MaterialTheme.typography.titleSmall)
        if (block.slots.isEmpty()) {
            if (block.fallbackText.isNotBlank()) Text(block.fallbackText, style = MaterialTheme.typography.bodyMedium)
            return@Column
        }
        val days = block.slots.mapNotNull { it.day() }.distinct()
        FlowRow(horizontalArrangement = Arrangement.spacedBy(spacing.small)) {
            block.slots.forEach { slot ->
                val day = slot.day()
                val label = if (days.size > 1 && day != null && day.toString() != block.date) "${UkFormats.weekdayShort(day)} ${slot.time}" else slot.time
                FilterChip(
                    selected = false,
                    enabled = enabled,
                    onClick = { onSlot(slot) },
                    label = { Text(label) },
                    leadingIcon = if (slot.recommended) {
                        { Icon(Icons.Filled.Star, contentDescription = stringResource(R.string.agent_slot_recommended)) }
                    } else {
                        null
                    },
                    modifier = Modifier.testTag(TAG_SLOT_PREFIX + slot.start),
                )
            }
        }
        if (block.key == null) {
            Text(stringResource(R.string.agent_slot_book_hint), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
}

private fun CardSlot.day(): LocalDate? = date?.let { runCatching { LocalDate.parse(it) }.getOrNull() } ?: startsAt?.toLocalDate()

/**
 * The text for the clients (scenario 5): the full one and the SMS one, each with «Змінити текст» while the plan is open.
 * Placeholders like {ім'я} are filled for every client by the server.
 */
@Composable
private fun TextEditableView(block: CardBlock.TextEditable, editable: Boolean, onSave: (key: String, text: String) -> Unit) {
    val spacing = NailsTheme.spacing
    var sms by rememberSaveable(block.key) { mutableStateOf(false) }
    var editing by rememberSaveable(block.key) { mutableStateOf(false) }
    val smsKey = block.smsKey
    val smsValue = block.smsValue
    val shown = if (sms && smsValue != null) smsValue else block.value
    Column(verticalArrangement = Arrangement.spacedBy(spacing.extraSmall), modifier = Modifier.testTag(TAG_TEXT_EDITABLE)) {
        Text(block.label, style = MaterialTheme.typography.titleSmall)
        if (smsKey != null && smsValue != null) {
            SingleChoiceSegmentedButtonRow(modifier = Modifier.fillMaxWidth()) {
                listOf(false, true).forEachIndexed { index, isSms ->
                    SegmentedButton(
                        selected = sms == isSms,
                        onClick = { sms = isSms },
                        shape = SegmentedButtonDefaults.itemShape(index, 2),
                        label = { Text(stringResource(if (isSms) R.string.agent_text_tab_sms else R.string.agent_text_tab_full)) },
                    )
                }
            }
        }
        Surface(color = MaterialTheme.colorScheme.surfaceContainerHigh, shape = MaterialTheme.shapes.small, modifier = Modifier.fillMaxWidth()) {
            Text(shown, style = MaterialTheme.typography.bodyMedium, modifier = Modifier.padding(spacing.small).testTag(TAG_TEXT_SHOWN))
        }
        if (editable) {
            TextButton(onClick = { editing = true }, modifier = Modifier.testTag(TAG_TEXT_EDIT)) { Text(stringResource(R.string.agent_text_edit)) }
        }
    }
    if (editing) {
        val key = if (sms && smsKey != null) smsKey else block.key
        TextEditDialog(
            initial = shown,
            onDismiss = { editing = false },
            onSave = { text ->
                editing = false
                if (text.isNotBlank() && text != shown) onSave(key, text.trim())
            },
        )
    }
}

@Composable
private fun TextEditDialog(initial: String, onDismiss: () -> Unit, onSave: (String) -> Unit) {
    var text by rememberSaveable { mutableStateOf(initial) }
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(stringResource(R.string.agent_text_edit)) },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(NailsTheme.spacing.small)) {
                OutlinedTextField(
                    value = text,
                    onValueChange = { text = it },
                    minLines = 3,
                    maxLines = 8,
                    modifier = Modifier.fillMaxWidth().testTag(TAG_TEXT_FIELD),
                )
                Text(stringResource(R.string.agent_text_placeholders), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
        },
        confirmButton = {
            TextButton(onClick = { onSave(text) }, enabled = text.isNotBlank(), modifier = Modifier.testTag(TAG_TEXT_SAVE)) {
                Text(stringResource(R.string.agent_text_save))
            }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text(stringResource(R.string.agent_text_cancel)) } },
    )
}

/** Under the items: what happens to the plan now and what the master can do with it. */
@Composable
private fun PlanFooter(card: AgentCard, state: PlanCardState, expired: Boolean, isOnline: Boolean, callbacks: CardCallbacks) {
    val spacing = NailsTheme.spacing
    val plan = state.plan
    // 409 plan_expired brings the expired card; the status line below says it, no need to say it twice.
    val gone = expired || state.problem == PlanProblem.Expired
    Column(verticalArrangement = Arrangement.spacedBy(spacing.small), modifier = Modifier.testTag(TAG_PLAN_FOOTER)) {
        state.problem?.takeUnless { it == PlanProblem.Expired }?.let { ProblemView(it) }
        when {
            plan.isOpen && !gone -> OpenPlanActions(card, state, isOnline, callbacks)
            plan.isExecuted -> ExecutedPlan(card, state, isOnline, callbacks)
            else -> StatusLine(planStatusText(if (gone) AgentPlan.EXPIRED else plan.status))
        }
    }
}

@Composable
private fun OpenPlanActions(card: AgentCard, state: PlanCardState, isOnline: Boolean, callbacks: CardCallbacks) {
    val spacing = NailsTheme.spacing
    val actions = card.actions
    val confirmEnabled = actions?.confirmEnabled == true
    val busy = state.action != null
    if (!confirmEnabled) {
        // A disabled main button says what is missing (architecture 10.24).
        val text = when {
            card.items.none { it.enabled } -> R.string.agent_plan_nothing_on
            else -> R.string.agent_plan_choose_first
        }
        Text(stringResource(text), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.error, modifier = Modifier.testTag(TAG_PLAN_HINT))
    }
    FlowRow(horizontalArrangement = Arrangement.spacedBy(spacing.small), verticalArrangement = Arrangement.spacedBy(spacing.small)) {
        Button(
            onClick = callbacks.onConfirm,
            enabled = confirmEnabled && !busy && isOnline,
            modifier = Modifier.testTag(TAG_PLAN_CONFIRM),
        ) {
            if (state.action == PlanAction.Confirm) {
                ButtonProgress()
            } else {
                Text(actions?.confirmLabel ?: stringResource(R.string.agent_plan_confirm))
            }
        }
        OutlinedButton(onClick = callbacks.onReject, enabled = !busy && isOnline, modifier = Modifier.testTag(TAG_PLAN_REJECT)) {
            if (state.action == PlanAction.Reject) ButtonProgress() else Text(actions?.rejectLabel ?: stringResource(R.string.agent_plan_reject))
        }
    }
    val deadline = card.expiresAt
    Text(
        text = if (deadline != null) {
            stringResource(R.string.agent_plan_waiting, UkFormats.time(deadline.toZonedDateTime()))
        } else {
            stringResource(R.string.agent_plan_waiting_no_deadline)
        },
        style = MaterialTheme.typography.bodySmall,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
        modifier = Modifier.testTag(TAG_PLAN_STATUS),
    )
}

/** «Виконано» (or what failed) and «Відкотити» — after the master agreed in a dialog. */
@Composable
private fun ExecutedPlan(card: AgentCard, state: PlanCardState, isOnline: Boolean, callbacks: CardCallbacks) {
    var askUndo by rememberSaveable { mutableStateOf(false) }
    val result = card.result
    val total = result?.let { it.executed + it.failed + it.skipped } ?: 0
    Row(verticalAlignment = Alignment.CenterVertically, modifier = Modifier.fillMaxWidth()) {
        val partial = state.plan.status == AgentPlan.PARTIALLY_EXECUTED
        val text = if (partial && result != null) {
            stringResource(R.string.agent_plan_partially_executed_count, result.failed + result.skipped, total)
        } else {
            stringResource(planStatusText(state.plan.status))
        }
        IconLine(
            icon = if (partial) Icons.Filled.Warning else Icons.Filled.CheckCircle,
            text = text,
            color = MaterialTheme.colorScheme.onSurface,
            iconTint = if (partial) MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.primary,
            modifier = Modifier.weight(1f).testTag(TAG_PLAN_STATUS),
        )
        if (card.origin != AgentCard.ORIGIN_UNDO) {
            TextButton(
                onClick = { askUndo = true },
                enabled = state.action == null && isOnline,
                modifier = Modifier.testTag(TAG_PLAN_UNDO),
            ) {
                if (state.action == PlanAction.Undo) ButtonProgress() else Text(stringResource(R.string.agent_plan_undo))
            }
        }
    }
    if (askUndo) {
        AlertDialog(
            onDismissRequest = { askUndo = false },
            title = { Text(stringResource(R.string.agent_undo_title)) },
            text = { Text(stringResource(R.string.agent_undo_text)) },
            confirmButton = {
                TextButton(
                    onClick = {
                        askUndo = false
                        callbacks.onUndo()
                    },
                    modifier = Modifier.testTag(TAG_UNDO_CONFIRM),
                ) { Text(stringResource(R.string.agent_undo_confirm)) }
            },
            dismissButton = { TextButton(onClick = { askUndo = false }) { Text(stringResource(R.string.agent_undo_keep)) } },
        )
    }
}

/** Why the last action did not go through; the plan card above is already the fresh one where the server sent it. */
@Composable
private fun ProblemView(problem: PlanProblem) {
    val spacing = NailsTheme.spacing
    val text = when (problem) {
        is PlanProblem.Changed -> problem.detail ?: stringResource(R.string.agent_plan_changed)
        PlanProblem.Expired -> stringResource(R.string.agent_plan_expired)
        is PlanProblem.Refused -> problem.message ?: stringResource(R.string.agent_plan_error_other)
        is PlanProblem.UndoRefused -> problem.detail ?: stringResource(R.string.agent_plan_undo_refused)
        is PlanProblem.Failed -> if (problem.error is ApiError.Network) {
            stringResource(R.string.agent_plan_error_network)
        } else {
            stringResource(R.string.agent_plan_error_other)
        }
    }
    Column(verticalArrangement = Arrangement.spacedBy(spacing.extraSmall), modifier = Modifier.testTag(TAG_PLAN_PROBLEM)) {
        IconLine(Icons.Filled.Warning, text, MaterialTheme.colorScheme.error)
        // The undo plan explains item by item why it could not run.
        (problem as? PlanProblem.UndoRefused)?.card?.items?.flatMap { it.blocks }
            ?.filter { it is CardBlock.Warning || it is CardBlock.Lines }
            ?.forEach { block ->
                Text(
                    (block as? CardBlock.Warning)?.text ?: block.fallbackText,
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
    }
}

@Composable
private fun StatusLine(text: Int) {
    Text(
        text = stringResource(text),
        style = MaterialTheme.typography.bodyMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
        modifier = Modifier.testTag(TAG_PLAN_STATUS),
    )
}

@Composable
private fun IconLine(
    icon: ImageVector,
    text: String,
    color: Color,
    modifier: Modifier = Modifier,
    iconTint: Color = color,
    style: TextStyle = MaterialTheme.typography.bodyMedium,
) {
    val spacing = NailsTheme.spacing
    Row(horizontalArrangement = Arrangement.spacedBy(spacing.small), verticalAlignment = Alignment.Top, modifier = modifier) {
        Icon(icon, contentDescription = null, tint = iconTint, modifier = Modifier.size(spacing.gridIconSize))
        Text(text, style = style, color = color)
    }
}

/** Where the plan is when nothing can be done with it any more. */
private fun planStatusText(status: String?): Int = when (status) {
    AgentPlan.EXECUTED -> R.string.agent_plan_executed
    AgentPlan.PARTIALLY_EXECUTED -> R.string.agent_plan_partially_executed
    AgentPlan.REJECTED -> R.string.agent_plan_rejected
    AgentPlan.EXPIRED -> R.string.agent_plan_expired
    AgentPlan.SUPERSEDED -> R.string.agent_plan_superseded
    AgentPlan.REVERTED -> R.string.agent_plan_reverted
    else -> R.string.agent_plan_waiting_no_deadline
}

private fun AgentCard.hasUnknownBlocks(): Boolean =
    (notices + blocks + items.flatMap { it.blocks }).any { it is CardBlock.Other && it.fallbackText.isNotBlank() }

internal const val TAG_CARD = "agent_card"
internal const val TAG_CARD_TITLE = "agent_card_title"
internal const val TAG_ITEM_PREFIX = "agent_item_"
internal const val TAG_ITEM_STATUS = "agent_item_status"
internal const val TAG_TOGGLE_PREFIX = "agent_toggle_"
internal const val TAG_CHOICE_PREFIX = "agent_choice_"
internal const val TAG_OPTION_PREFIX = "agent_option_"
internal const val TAG_SLOTS = "agent_slots"
internal const val TAG_SLOT_PREFIX = "agent_slot_"
internal const val TAG_TEXT_EDITABLE = "agent_text_editable"
internal const val TAG_TEXT_SHOWN = "agent_text_shown"
internal const val TAG_TEXT_EDIT = "agent_text_edit"
internal const val TAG_TEXT_FIELD = "agent_text_field"
internal const val TAG_TEXT_SAVE = "agent_text_save"
internal const val TAG_PLAN_FOOTER = "agent_plan_footer"
internal const val TAG_PLAN_STATUS = "agent_plan_status"
internal const val TAG_PLAN_HINT = "agent_plan_hint"
internal const val TAG_PLAN_CONFIRM = "agent_plan_confirm"
internal const val TAG_PLAN_REJECT = "agent_plan_reject"
internal const val TAG_PLAN_UNDO = "agent_plan_undo"
internal const val TAG_PLAN_PROBLEM = "agent_plan_problem"
internal const val TAG_PLAN_UPDATING = "agent_plan_updating"
internal const val TAG_UNDO_CONFIRM = "agent_undo_confirm"
