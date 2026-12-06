import com.android.build.api.dsl.LibraryExtension
import org.gradle.api.Plugin
import org.gradle.api.Project
import org.gradle.kotlin.dsl.configure
import org.gradle.kotlin.dsl.dependencies
import ua.nails.buildlogic.NailsSdk
import ua.nails.buildlogic.configureDependencyLocking
import ua.nails.buildlogic.configureKotlinAndroid
import ua.nails.buildlogic.lib
import ua.nails.buildlogic.libs
import ua.nails.buildlogic.pluginId

class AndroidLibraryConventionPlugin : Plugin<Project> {
    override fun apply(target: Project) = with(target) {
        pluginManager.apply(libs.pluginId("android-library"))
        extensions.configure<LibraryExtension> {
            configureKotlinAndroid(this)
            lint.targetSdk = NailsSdk.TARGET_SDK
            testOptions.targetSdk = NailsSdk.TARGET_SDK
        }
        dependencies {
            "testImplementation"(libs.lib("junit"))
            "testImplementation"(libs.lib("kotlinx-coroutines-test"))
        }
        configureDependencyLocking()
    }
}
