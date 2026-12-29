<?php
declare(strict_types=1);

namespace ProjectO\Modules\FinanceReimbursement;

use PDO;
use PDOStatement;
use ProjectO\HttpException;
use ProjectO\Storage\ImageUpload;
use ProjectO\Storage\ObjectStorageInterface;
use Throwable;

/**
 * 个人报销收据图片（49 号设计与交付记录）。
 *
 * 规则：
 *  - 收据只属于报销记录本人；所有读取/写入按 user_id 归属校验，越权统一 404；
 *  - 每条最多 10 张，单张 ≤5 MiB，PNG/JPEG/GIF/BMP/WebP（复用 ImageUpload）；
 *  - 仅待报销记录可新增/删除收据；已报销记录 409（先恢复为待报销）；
 *  - 对象存私有存储，键为 reimbursements/<user_id>/<record_id>/<32 hex>.<ext>；
 *  - 先写库再清对象或先传对象后写库失败清理：删除/删记录先提交数据库，再尽力清理对象，
 *    清理失败只写日志，不恢复已删记录，避免出现可访问的数据库/对象不一致入口。
 */
final class ReimbursementReceiptService
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * 记录本人的收据元数据列表（按上传顺序）；记录不存在或非本人 404。
     *
     * @return list<array{receipt_id:int,record_id:int,original_name:string,content_type:string,file_size:int,created_at:string}>
     */
    public function receiptsForRecord(int $userId, int $recordId): array
    {
        $this->requireOwnedRecord($userId, $recordId);

        $statement = $this->execute(
            'SELECT receipt_id, record_id, original_name, content_type, file_size, created_at
             FROM reimbursement_receipts WHERE record_id = :record_id ORDER BY receipt_id ASC',
            ['record_id' => $recordId]
        );
        $receipts = [];
        foreach ($statement->fetchAll() as $row) {
            $receipts[] = [
                'receipt_id' => (int) $row['receipt_id'],
                'record_id' => (int) $row['record_id'],
                'original_name' => (string) $row['original_name'],
                'content_type' => (string) $row['content_type'],
                'file_size' => (int) $row['file_size'],
                'created_at' => (string) $row['created_at'],
            ];
        }

        return $receipts;
    }

    /**
     * 校验记录归属、待报销状态与上限；上传对象后写库；写库失败清理对象。
     *
     * @throws HttpException 404 记录不存在/非本人；409 已报销；422 上限或图片非法
     */
    public function add(
        int $userId,
        int $recordId,
        string $temporaryPath,
        string $originalName,
        ObjectStorageInterface $storage
    ): int {
        $objectKey = null;
        $uploaded = false;
        $this->db->beginTransaction();
        try {
            $record = $this->fetchRecordForUpdate($userId, $recordId);
            if ($record === null) {
                throw new HttpException('报销记录不存在。', 404);
            }
            if ((string) $record['status'] !== 'pending') {
                throw new HttpException(
                    '已报销记录已锁定，暂不能新增收据；请先恢复为待报销。',
                    409
                );
            }

            $countStatement = $this->execute(
                'SELECT COUNT(*) FROM reimbursement_receipts WHERE record_id = :record_id',
                ['record_id' => $recordId]
            );
            $existing = (int) $countStatement->fetchColumn();
            if ($existing >= ReimbursementService::MAX_RECEIPTS) {
                throw new HttpException(
                    '每条报销最多上传 ' . ReimbursementService::MAX_RECEIPTS . ' 张收据图片。',
                    422
                );
            }

            $image = ImageUpload::inspect($temporaryPath);
            $normalizedName = ImageUpload::originalName($originalName, $image['extension']);
            $objectKey = 'reimbursements/' . $userId . '/' . $recordId . '/'
                . bin2hex(random_bytes(16)) . '.' . $image['extension'];

            $storage->upload($objectKey, $temporaryPath, $image['mime']);
            $uploaded = true;

            $this->execute(
                'INSERT INTO reimbursement_receipts
                    (record_id, object_key, original_name, content_type, file_size, uploaded_by, created_at)
                 VALUES
                    (:record_id, :object_key, :original_name, :content_type, :file_size, :uploaded_by, :created_at)',
                [
                    'record_id' => $recordId,
                    'object_key' => $objectKey,
                    'original_name' => $normalizedName,
                    'content_type' => $image['mime'],
                    'file_size' => $image['size'],
                    'uploaded_by' => $userId,
                    'created_at' => gmdate('Y-m-d H:i:s'),
                ]
            );
            $receiptId = (int) $this->db->lastInsertId();
            $this->db->commit();

            return $receiptId;
        } catch (Throwable $exception) {
            $this->safeRollback();
            if ($uploaded && $objectKey !== null) {
                try {
                    $storage->delete($objectKey);
                } catch (Throwable $cleanupException) {
                    error_log(
                        'Unable to remove an unreferenced reimbursement receipt object: '
                            . get_class($cleanupException)
                    );
                }
            }
            throw $exception;
        }
    }

    /**
     * 校验归属、待报销与收据归属；先删库再删对象（对象清理失败记日志）。
     *
     * @throws HttpException 404 记录/收据不存在或不属于；409 已报销
     */
    public function delete(
        int $userId,
        int $recordId,
        int $receiptId,
        ObjectStorageInterface $storage
    ): void {
        $objectKey = null;
        $this->db->beginTransaction();
        try {
            $record = $this->fetchRecordForUpdate($userId, $recordId);
            if ($record === null) {
                throw new HttpException('报销记录不存在。', 404);
            }
            if ((string) $record['status'] !== 'pending') {
                throw new HttpException(
                    '已报销记录已锁定，暂不能删除收据；请先恢复为待报销。',
                    409
                );
            }

            $receipt = $this->execute(
                'SELECT receipt_id, object_key FROM reimbursement_receipts
                 WHERE receipt_id = :receipt_id AND record_id = :record_id'
                    . $this->forUpdateSql(),
                ['receipt_id' => $receiptId, 'record_id' => $recordId]
            )->fetch();
            if ($receipt === false) {
                throw new HttpException('收据不存在。', 404);
            }
            $objectKey = (string) $receipt['object_key'];

            $delete = $this->execute(
                'DELETE FROM reimbursement_receipts WHERE receipt_id = :receipt_id AND record_id = :record_id',
                ['receipt_id' => $receiptId, 'record_id' => $recordId]
            );
            if ($delete->rowCount() !== 1) {
                throw new HttpException('收据不存在。', 404);
            }
            $this->db->commit();
        } catch (Throwable $exception) {
            $this->safeRollback();
            throw $exception;
        }

        // 数据库已提交：对象清理失败只记录日志，不回滚已删的收据记录。
        if ($objectKey !== null && $objectKey !== '') {
            try {
                $storage->delete($objectKey);
            } catch (Throwable $exception) {
                error_log(
                    'Unable to remove reimbursement receipt object ' . $receiptId . ': '
                        . get_class($exception)
                );
            }
        }
    }

    /**
     * 查看用：按 receipt_id 反查并校验属于该用户；不要求待报销。
     *
     * @return array{receipt_id:int,record_id:int,object_key:string,original_name:string,content_type:string,file_size:int,uploaded_by:int,created_at:string}
     * @throws HttpException 不存在或非本人 404
     */
    public function requireOwnedReceipt(int $userId, int $receiptId): array
    {
        if ($userId < 1 || $receiptId < 1) {
            throw new HttpException('收据不存在。', 404);
        }
        $row = $this->execute(
            'SELECT rc.receipt_id, rc.record_id, rc.object_key, rc.original_name, rc.content_type,
                    rc.file_size, rc.uploaded_by, rc.created_at
             FROM reimbursement_receipts rc
             JOIN reimbursement_records r ON r.record_id = rc.record_id
             WHERE rc.receipt_id = :receipt_id AND r.user_id = :user_id',
            ['receipt_id' => $receiptId, 'user_id' => $userId]
        )->fetch();
        if ($row === false) {
            throw new HttpException('收据不存在。', 404);
        }

        return [
            'receipt_id' => (int) $row['receipt_id'],
            'record_id' => (int) $row['record_id'],
            'object_key' => (string) $row['object_key'],
            'original_name' => (string) $row['original_name'],
            'content_type' => (string) $row['content_type'],
            'file_size' => (int) $row['file_size'],
            'uploaded_by' => (int) $row['uploaded_by'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * 记录删除后清理对象；失败只记日志，不抛异常（数据库删除已提交）。
     *
     * @param list<string> $objectKeys
     */
    public function removeStoredObjects(array $objectKeys, ObjectStorageInterface $storage): void
    {
        foreach ($objectKeys as $objectKey) {
            if (!is_string($objectKey) || $objectKey === '') {
                continue;
            }
            try {
                $storage->delete($objectKey);
            } catch (Throwable $exception) {
                error_log(
                    'Unable to remove reimbursement receipt object ' . $objectKey . ': '
                        . get_class($exception)
                );
            }
        }
    }

    /**
     * @return array{record_id:int,user_id:int,status:string}|null
     */
    private function fetchRecordForUpdate(int $userId, int $recordId): ?array
    {
        if ($userId < 1 || $recordId < 1) {
            return null;
        }
        $row = $this->execute(
            'SELECT record_id, user_id, status FROM reimbursement_records
             WHERE record_id = :record_id AND user_id = :user_id' . $this->forUpdateSql(),
            ['record_id' => $recordId, 'user_id' => $userId]
        )->fetch();

        return $row === false ? null : $row;
    }

    private function requireOwnedRecord(int $userId, int $recordId): void
    {
        if ($this->fetchRecordForUpdate($userId, $recordId) === null) {
            throw new HttpException('报销记录不存在。', 404);
        }
    }

    /**
     * @param array<string, string|int|null> $params
     */
    private function execute(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        foreach ($params as $name => $value) {
            $key = ':' . ltrim((string) $name, ':');
            if ($value === null) {
                $statement->bindValue($key, null, PDO::PARAM_NULL);
            } elseif (is_int($value)) {
                $statement->bindValue($key, $value, PDO::PARAM_INT);
            } else {
                $statement->bindValue($key, (string) $value, PDO::PARAM_STR);
            }
        }
        $statement->execute();

        return $statement;
    }

    private function forUpdateSql(): string
    {
        $driver = (string) $this->db->getAttribute(PDO::ATTR_DRIVER_NAME);

        return $driver === 'mysql' ? ' FOR UPDATE' : '';
    }

    private function safeRollback(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }
}
