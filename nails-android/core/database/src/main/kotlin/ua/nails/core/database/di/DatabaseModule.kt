package ua.nails.core.database.di

import android.content.Context
import androidx.room3.Room
import dagger.Module
import dagger.Provides
import dagger.hilt.InstallIn
import dagger.hilt.android.qualifiers.ApplicationContext
import dagger.hilt.components.SingletonComponent
import javax.inject.Singleton
import ua.nails.core.database.CalendarCacheDao
import ua.nails.core.database.ClientMergeDao
import ua.nails.core.database.NailsCacheDatabase

@Module
@InstallIn(SingletonComponent::class)
internal object DatabaseModule {
    @Provides
    @Singleton
    fun database(@ApplicationContext context: Context): NailsCacheDatabase =
        Room.databaseBuilder(context, NailsCacheDatabase::class.java, NailsCacheDatabase.FILE_NAME)
            .fallbackToDestructiveMigration(dropAllTables = true)
            .build()

    @Provides
    fun calendarCacheDao(database: NailsCacheDatabase): CalendarCacheDao = database.calendarCacheDao()

    @Provides
    fun clientMergeDao(database: NailsCacheDatabase): ClientMergeDao = database.clientMergeDao()
}
