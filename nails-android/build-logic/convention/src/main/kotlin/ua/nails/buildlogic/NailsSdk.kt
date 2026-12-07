package ua.nails.buildlogic

import org.gradle.api.JavaVersion

/** Single place for SDK levels and bytecode target (architecture 2.4 and 10.1). */
internal object NailsSdk {
    const val COMPILE_SDK = 37
    const val COMPILE_SDK_MINOR = 1
    const val TARGET_SDK = 37
    const val MIN_SDK = 29 // Android 10

    /** Default SDK for Robolectric is set per module in src/test/resources/robolectric.properties. */
    val JAVA_VERSION = JavaVersion.VERSION_17
}
