package ua.nails.core.data

import javax.inject.Qualifier

/** Coroutine scope that lives as long as the process (work that must outlive a screen). */
@Qualifier
@Retention(AnnotationRetention.BINARY)
annotation class ApplicationScope
