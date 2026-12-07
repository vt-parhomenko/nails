package ua.nails.feature.agent

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Warning
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedCard
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.res.stringResource
import ua.nails.core.designsystem.theme.NailsTheme
import ua.nails.core.model.AgentCard
import ua.nails.core.model.CardBlock
import ua.nails.core.model.CardItem

/**
 * A card of `card_schema: 1` read-only (plan 1.6.2): the title, the warnings over the items, then every block — headers,
 * lines and warnings as they are, any other block as its `fallback_text` (architecture 8.5.4). Chips, choices,
 * switches, editable texts, contact actions and the confirmation are the renderer of plan 1.6.3.
 */
@Composable
internal fun AgentCardView(card: AgentCard, planStatus: String?, modifier: Modifier = Modifier) {
    val spacing = NailsTheme.spacing
    OutlinedCard(modifier = modifier.fillMaxWidth().testTag(TAG_CARD)) {
        Column(modifier = Modifier.padding(spacing.medium), verticalArrangement = Arrangement.spacedBy(spacing.small)) {
            card.title?.let { Text(it, style = MaterialTheme.typography.titleMedium) }
            card.notices.forEach { BlockView(it) }
            card.blocks.forEach { BlockView(it) }
            card.items.forEachIndexed { index, item ->
                if (index > 0 || card.title != null) HorizontalDivider()
                ItemView(item)
            }
            if (card.isPlan) {
                Text(
                    text = stringResource(planStatusText(planStatus ?: card.status)),
                    style = MaterialTheme.typography.bodyMedium,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.testTag(TAG_PLAN_STATUS),
                )
            }
        }
    }
}

@Composable
private fun ItemView(item: CardItem) {
    val spacing = NailsTheme.spacing
    Column(verticalArrangement = Arrangement.spacedBy(spacing.extraSmall)) {
        item.blocks.forEach { BlockView(it, muted = !item.enabled) }
    }
}

@Composable
private fun BlockView(block: CardBlock, muted: Boolean = false) {
    val spacing = NailsTheme.spacing
    val color = if (muted) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface
    when (block) {
        is CardBlock.Header -> Text(block.text, style = MaterialTheme.typography.titleSmall, color = color)
        is CardBlock.Lines -> Column {
            block.lines.forEach { Text(it, style = MaterialTheme.typography.bodyMedium, color = color) }
        }
        is CardBlock.Warning -> Row(horizontalArrangement = Arrangement.spacedBy(spacing.small), verticalAlignment = Alignment.Top) {
            Icon(
                Icons.Filled.Warning,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.error,
                modifier = Modifier.size(spacing.gridIconSize),
            )
            Text(block.text, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurface)
        }
        is CardBlock.Other -> if (block.fallbackText.isNotBlank()) {
            Text(block.fallbackText, style = MaterialTheme.typography.bodyMedium, color = color)
        }
    }
}

/** Where the plan is; `proposed` waits for the confirmation of plan 1.6.3. */
private fun planStatusText(status: String?): Int = when (status) {
    "executed" -> R.string.agent_plan_executed
    "partially_executed" -> R.string.agent_plan_partially_executed
    "rejected" -> R.string.agent_plan_rejected
    "expired" -> R.string.agent_plan_expired
    "superseded" -> R.string.agent_plan_superseded
    "reverted" -> R.string.agent_plan_reverted
    else -> R.string.agent_plan_proposed
}

internal const val TAG_CARD = "agent_card"
internal const val TAG_PLAN_STATUS = "agent_plan_status"
