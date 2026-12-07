// «Статистика» (architecture 10.4, plan 1.4.5): records, money, clients, top services, sources and credits in percent.
plugins {
    alias(libs.plugins.nails.android.feature)
    alias(libs.plugins.kotlin.serialization)
}

android {
    namespace = "ua.nails.feature.stats"
}
