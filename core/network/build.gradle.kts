plugins {
    alias(libs.plugins.nails.android.library)
    alias(libs.plugins.nails.android.hilt)
    alias(libs.plugins.kotlin.serialization)
}

android {
    namespace = "ua.nails.core.network"
}

dependencies {
    api(project(":core:model"))
    implementation(platform(libs.okhttp.bom))
    implementation(libs.okhttp)
    // Server-sent events of the Mercure hub (RealtimeClient, plan 1.4.7).
    implementation(libs.okhttp.sse)
    implementation(libs.retrofit)
    implementation(libs.retrofit.kotlinx.serialization)
    // Public: Problem.extensions is a JsonObject (problem members like `alternatives` of slot_taken).
    api(libs.kotlinx.serialization.json)
    implementation(libs.kotlinx.coroutines.core)
    // Logging only in debug builds, with Authorization redacted (architecture 10.9).
    debugImplementation(libs.okhttp.logging)

    testImplementation(platform(libs.okhttp.bom))
    testImplementation(libs.okhttp.mockwebserver3)
}
