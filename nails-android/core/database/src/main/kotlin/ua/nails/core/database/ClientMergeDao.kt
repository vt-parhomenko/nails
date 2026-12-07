package ua.nails.core.database

import androidx.room3.ColumnInfo
import androidx.room3.Dao
import androidx.room3.Entity
import androidx.room3.Index
import androidx.room3.Insert
import androidx.room3.OnConflictStrategy
import androidx.room3.PrimaryKey
import androidx.room3.Query
import kotlinx.coroutines.flow.Flow

/**
 * A merge of two clients done on this device (architecture 10.15). The API gives the merge id only in the answer of
 * POST /clients/merge and has no list of merges, so the app keeps it to offer «Роз'єднати» in the card of the client
 * that stayed. Personal data of the account: cleared with the rest of the cache on sign-out (architecture 10.9).
 */
@Entity(tableName = "client_merges", indices = [Index("into_client_id")])
data class ClientMergeEntity(
    @PrimaryKey @ColumnInfo(name = "merge_id") val mergeId: String,
    @ColumnInfo(name = "into_client_id") val intoClientId: String,
    @ColumnInfo(name = "from_client_id") val fromClientId: String,
    @ColumnInfo(name = "from_name") val fromName: String,
    @ColumnInfo(name = "from_phone") val fromPhone: String?,
    /** Epoch milliseconds. */
    @ColumnInfo(name = "merged_at") val mergedAt: Long,
)

@Dao
interface ClientMergeDao {
    /** Merges into [intoClientId], newest first; emits again after every change. */
    @Query("SELECT * FROM client_merges WHERE into_client_id = :intoClientId ORDER BY merged_at DESC")
    fun observeInto(intoClientId: String): Flow<List<ClientMergeEntity>>

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    suspend fun insert(merge: ClientMergeEntity)

    @Query("DELETE FROM client_merges WHERE merge_id = :mergeId")
    suspend fun delete(mergeId: String)

    /** Sign-out, another account (architecture 10.9). */
    @Query("DELETE FROM client_merges")
    suspend fun clear()
}
