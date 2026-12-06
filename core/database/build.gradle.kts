// Room 3 cache of the last "Сьогодні" and "Тиждень" responses only (architecture 10.2, 10.7).
plugins {
    alias(libs.plugins.nails.android.library)
    alias(libs.plugins.nails.android.hilt)
    alias(libs.plugins.nails.android.room)
    alias(libs.plugins.kotlin.serialization)
}

android {
    namespace = "ua.nails.core.database"
}

dependencies {
    implementation(libs.kotlinx.serialization.json)
    implementation(libs.kotlinx.coroutines.core)

    testImplementation(libs.robolectric)
    testImplementation(libs.androidx.test.core)
    testImplementation(libs.turbine)
}
