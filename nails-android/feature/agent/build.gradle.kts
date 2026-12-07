// The voice layer of the assistant (architecture 10.3, 10.5; plan 1.6.1): the microphone button, recording, the
// assistant sheet with the text field. Agent cards and the action log come in plan 1.6.3 and 1.6.6.
plugins {
    alias(libs.plugins.nails.android.feature)
    alias(libs.plugins.kotlin.serialization)
}

android {
    namespace = "ua.nails.feature.agent"
}

dependencies {
    // The microphone permission request (rememberLauncherForActivityResult).
    implementation(libs.androidx.activity.compose)
}
