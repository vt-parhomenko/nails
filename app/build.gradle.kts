plugins {
    alias(libs.plugins.nails.android.application)
    alias(libs.plugins.nails.android.compose)
    alias(libs.plugins.nails.android.hilt)
    alias(libs.plugins.kotlin.serialization)
}

// Temporary identity and API URLs live in gradle.properties (one place, see the comment there).
fun prop(name: String): String = providers.gradleProperty(name).get()
fun quoted(value: String) = "\"" + value.replace("\\", "\\\\").replace("\"", "\\\"") + "\""

android {
    namespace = "ua.nails.app"

    defaultConfig {
        applicationId = prop("nails.applicationId")
        versionCode = prop("nails.versionCode").toInt()
        versionName = prop("nails.versionName")
        resValue("string", "app_name", prop("nails.appName"))
        // Google Play page for "Оновіть застосунок" (426): the release id, without the debug suffix.
        buildConfigField("String", "STORE_PACKAGE", quoted(prop("nails.applicationId")))
    }

    buildTypes {
        debug {
            applicationIdSuffix = ".debug"
            versionNameSuffix = "-debug"
            buildConfigField("String", "API_BASE_URL", quoted(prop("nails.apiBaseUrl.debug")))
        }
        release {
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
            buildConfigField("String", "API_BASE_URL", quoted(prop("nails.apiBaseUrl.release")))
        }
    }

    buildFeatures {
        buildConfig = true
        resValues = true
    }
}

dependencies {
    implementation(project(":core:model"))
    implementation(project(":core:network"))
    implementation(project(":core:data"))
    implementation(project(":core:datastore"))
    implementation(project(":core:database"))
    implementation(project(":core:designsystem"))
    implementation(project(":core:ui"))
    // Every feature module of architecture 10.2; the empty ones get screens in their plan tasks.
    implementation(project(":feature:auth"))
    implementation(project(":feature:schedule"))
    implementation(project(":feature:clients"))
    implementation(project(":feature:services"))
    implementation(project(":feature:rules"))
    implementation(project(":feature:inbox"))
    implementation(project(":feature:agent"))
    implementation(project(":feature:stats"))
    implementation(project(":feature:settings"))
    // Home screen widget of the schedule (plan 1.4.11); not a tab, `:app` gives it the links into the app.
    implementation(project(":feature:widget"))

    implementation(libs.androidx.core.ktx)
    implementation(libs.androidx.activity.compose)
    implementation(libs.androidx.lifecycle.runtime.compose)
    implementation(libs.androidx.lifecycle.viewmodel.compose)
    implementation(libs.androidx.lifecycle.viewmodel.navigation3)
    implementation(libs.androidx.navigation3.runtime)
    implementation(libs.androidx.navigation3.ui)
    implementation(libs.androidx.hilt.lifecycle.viewmodel.compose)
    implementation(libs.kotlinx.serialization.json)

    // App wiring tests on Robolectric with the real Hilt graph (network pointed at a closed local port).
    testImplementation(project(":core:testing"))
    testImplementation(libs.robolectric)
    testImplementation(libs.androidx.test.core)
    testImplementation(libs.hilt.android.testing)
    // RealtimeAppTest: the API and the Mercure hub played by a local server (plan 1.4.7).
    testImplementation(platform(libs.okhttp.bom))
    testImplementation(libs.okhttp.mockwebserver3)
    // RealtimeAppTest sets up ProcessLifecycleOwner as androidx.startup does on a device.
    testImplementation(libs.androidx.lifecycle.process)
    testImplementation(platform(libs.androidx.compose.bom))
    testImplementation(libs.androidx.compose.ui.test.junit4)
    // ScheduleWidgetAppTest: the widget's worker and Glance drawing in the real graph (plan 1.4.11).
    testImplementation(libs.androidx.work.testing)
    testImplementation(libs.androidx.glance.appwidget)
    kspTest(libs.hilt.compiler)
    kspTest(libs.kotlin.metadata.jvm)
}
