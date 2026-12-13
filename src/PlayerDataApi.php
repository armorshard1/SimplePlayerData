<?php

declare(strict_types=1);

namespace armorshard\simpleplayerdata;

use armorshard\tsarray\TsArray;
use Closure;
use Exception;
use InvalidArgumentException;
use Logger;
use OutOfBoundsException;
use PDO;
use PDOException;
use PDOStatement;
use pocketmine\event\EventPriority;
use pocketmine\event\player\PlayerLoginEvent;
use pocketmine\plugin\PluginBase;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use UnexpectedValueException;

use function array_key_first;
use function count;
use function is_string;
use function sprintf;
use function time;

final class PlayerDataApi {
    private PDO $db;
    private PDOStatement $selectUuidStmt;
    private PDOStatement $selectDataStmt;
    private PDOStatement $insertPlayerDataStmt;
    private PDOStatement $insertUsernameDataStmt;

    /**
     * Get the UUID last associated with the given username.
     *
     * @return ?UuidInterface The UUID or null if not found.
     *
     * @throws PlayerDataException When database operations fail.
     */
    public function getUuid(string $username): ?UuidInterface {
        try {
            $this->selectUuidStmt->execute([':username' => $username]);
            $rows = $this->selectUuidStmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) === 0) {
                return null;
            }
            $row = $rows[array_key_first($rows)];
            return Uuid::fromBytes(TsArray::getString($row, 'uuid'));
        } catch (PDOException|OutOfBoundsException|UnexpectedValueException|InvalidArgumentException $e) {
            throw new PlayerDataException(
                sprintf('Failed to retrieve UUID for "%s": %s', $username, $e->getMessage()),
                previous: $e,
            );
        } finally {
            self::stfu($this->selectUuidStmt->closeCursor(...));
        }
    }

    /**
     * Get saved player data.
     *
     * @param UuidInterface|string $uuidOrUsername The UUID or username of the player.
     *
     * @throws PlayerDataException When database operations fail.
     */
    public function getPlayerData(UuidInterface|string $uuidOrUsername): ?PlayerData {
        if (is_string($uuidOrUsername)) {
            //username
            $uuid = $this->getUuid($uuidOrUsername)?->getBytes();
            if ($uuid === null) {
                return null;
            }
        } else {
            //uuid
            $uuid = $uuidOrUsername->getBytes();
        }
        try {
            $this->selectDataStmt->bindValue(':uuid', $uuid, PDO::PARAM_LOB);
            $this->selectDataStmt->execute();
            $rows = $this->selectDataStmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) === 0) {
                return null;
            }
            $row = $rows[array_key_first($rows)];
            return new PlayerData(
                Uuid::fromBytes(TsArray::getString($row, 'uuid')),
                TsArray::getString($row, 'username'),
                TsArray::getInt($row, 'firstSeen'),
                TsArray::getInt($row, 'lastSeen'),
            );
        } catch (PDOException|OutOfBoundsException|UnexpectedValueException|InvalidArgumentException $e) {
            throw new PlayerDataException(
                sprintf('Failed to get player data for "%s": %s', (string) $uuidOrUsername, $e->getMessage()),
                previous: $e,
            );
        } finally {
            self::stfu($this->selectDataStmt->closeCursor(...));
        }
    }

    private static function stfu(Closure $f): void {
        try {
            $f();
        } catch (Exception $_ignored) { //@mago-expect lint:no-empty-catch-clause
        }
    }

    /**
     * @internal Do not use in plugins.
     *
     * @throws PDOException When opening the database fails.
     */
    public function __construct(
        string $dbpath,
        private readonly Logger $logger,
    ) {
        $db = new PDO(sprintf('sqlite:%s', $dbpath));
        $db->exec(
            'CREATE TABLE IF NOT EXISTS PlayerData '
            . '(uuid BLOB NOT NULL PRIMARY KEY, username TEXT COLLATE NOCASE NOT NULL, firstSeen INT NOT NULL, lastSeen INT NOT NULL)',
        );
        $db->exec(
            'CREATE TABLE IF NOT EXISTS UsernameData (username TEXT COLLATE NOCASE NOT NULL PRIMARY KEY, uuid BLOB NOT NULL)',
        );
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('PRAGMA synchronous=NORMAL');

        $this->selectUuidStmt = $db->prepare('SELECT uuid FROM UsernameData WHERE username = :username');
        $this->selectDataStmt = $db->prepare('SELECT * FROM PlayerData WHERE uuid = :uuid');
        $this->insertPlayerDataStmt = $db->prepare(
            'INSERT INTO PlayerData VALUES (:uuid, :username, :firstSeen, :lastSeen) '
            . 'ON CONFLICT(uuid) DO UPDATE SET username = :username, lastSeen = :lastSeen',
        );
        $this->insertUsernameDataStmt = $db->prepare('INSERT INTO UsernameData VALUES (:username, :uuid) '
        . 'ON CONFLICT(username) DO UPDATE SET uuid = :uuid');
        $this->db = $db;
    }

    /**
     * @internal Do not use in plugins.
     */
    public function registerEvents(PluginBase $plugin): void {
        $plugin
            ->getServer()
            ->getPluginManager()
            ->registerEvent(PlayerLoginEvent::class, $this->handleLogin(...), EventPriority::MONITOR, $plugin);
    }

    private function handleLogin(PlayerLoginEvent $ev): void {
        $this->updatePlayerData($ev->getPlayer()->getUniqueId(), $ev->getPlayer()->getName(), time());
    }

    private function updatePlayerData(UuidInterface $uuid, string $username, int $time): void {
        try {
            $this->db->beginTransaction();

            $this->insertPlayerDataStmt->bindValue(':uuid', $uuid->getBytes(), PDO::PARAM_LOB);
            $this->insertPlayerDataStmt->bindValue(':username', $username, PDO::PARAM_STR);
            $this->insertPlayerDataStmt->bindValue(':firstSeen', $time, PDO::PARAM_INT);
            $this->insertPlayerDataStmt->bindValue(':lastSeen', $time, PDO::PARAM_INT);
            $this->insertPlayerDataStmt->execute();

            $this->insertUsernameDataStmt->bindValue(':uuid', $uuid->getBytes(), PDO::PARAM_LOB);
            $this->insertUsernameDataStmt->bindValue(':username', $username, PDO::PARAM_STR);
            $this->insertUsernameDataStmt->execute();

            $this->db->commit();
        } catch (PDOException $e) {
            self::stfu($this->db->rollBack(...));
            $this->logger->critical(sprintf(
                'Cannot update players.db (username=%s uuid=%s): %s',
                $username,
                $uuid->toString(),
                $e->getMessage(),
            ));
            $this->logger->logException($e);
        }
    }

    /**
     * @internal Do not use in plugins.
     */
    public function close(): void {
        unset(
            $this->selectUuidStmt,
            $this->selectDataStmt,
            $this->insertPlayerDataStmt,
            $this->insertUsernameDataStmt,
            $this->db,
        );
    }
}
