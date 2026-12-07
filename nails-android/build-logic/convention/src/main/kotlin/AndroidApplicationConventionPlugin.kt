import com.android.build.api.dsl.ApplicationExtension
import org.gradle.api.Plugin
import org.gradle.api.Project
import org.gradle.kotlin.dsl.configure
import ua.nails.buildlogic.NailsSdk
import ua.nails.buildlogic.configureDependencyLocking
import ua.nails.buildlogic.configureKotlinAndroid
import ua.nails.buildlogic.libs
import ua.nails.buildlogic.pluginId

class AndroidApplicationConventionPlugin : Plugin<Project> {
    override fun apply(target: Project) = with(target) {
        pluginManager.apply(libs.pluginId("android-application"))
        extensions.configure<ApplicationExtension> {
            configureKotlinAndroid(this)
            defaultConfig.targetSdk = NailsSdk.TARGET_SDK
        }
        configureDependencyLocking()
    }
}
