package ua.nails.core.ui.navigation

import androidx.navigation3.runtime.NavKey
import kotlinx.serialization.Serializable

// The master's public face and results (plan 1.4.5): opened from «Ще», from «Поділитись» («Додати … у профілі») and
// later from the agent's cards (milestone 1.6), so the keys live here.

/** «Профіль»: name, city, address and how precisely it is shown, public phone, Instagram, Viber (`:feature:settings`). */
@Serializable
data object ProfileKey : NavKey

/** «Лендінг»: the master's page — texts, accent, photos, portfolio, address `example.ua/{slug}`, publication. */
@Serializable
data object LandingKey : NavKey

/** «Статистика» (`:feature:stats`). */
@Serializable
data object StatsKey : NavKey
