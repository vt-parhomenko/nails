package ua.example.nails.spike

import android.content.Context
import androidx.room3.Dao
import androidx.room3.Database
import androidx.room3.Entity
import androidx.room3.Insert
import androidx.room3.PrimaryKey
import androidx.room3.Query
import androidx.room3.Room
import androidx.room3.RoomDatabase
import dagger.Module
import dagger.Provides
import dagger.hilt.InstallIn
import dagger.hilt.android.qualifiers.ApplicationContext
import dagger.hilt.components.SingletonComponent
import javax.inject.Singleton
import kotlinx.coroutines.flow.Flow
import kotlinx.serialization.Serializable

@Serializable
@Entity(tableName = "notes")
data class Note(
    @PrimaryKey val id: String,
    val text: String,
)

@Dao
interface NoteDao {
    @Insert
    suspend fun insert(note: Note)

    @Query("SELECT * FROM notes ORDER BY id")
    fun observeAll(): Flow<List<Note>>

    @Query("SELECT COUNT(*) FROM notes")
    suspend fun count(): Int
}

@Database(entities = [Note::class], version = 1, exportSchema = true)
abstract class NoteDb : RoomDatabase() {
    abstract fun noteDao(): NoteDao
}

@Module
@InstallIn(SingletonComponent::class)
object DbModule {
    @Provides
    @Singleton
    fun db(@ApplicationContext context: Context): NoteDb =
        Room.databaseBuilder(context, NoteDb::class.java, "spike.db").build()

    @Provides
    fun noteDao(db: NoteDb): NoteDao = db.noteDao()
}
