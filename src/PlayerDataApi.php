<?php

declare(strict_types=1);

namespace armorshard\simpleplayerdata;

use armorshard\tsarray\TsArray;
use armorshard\xuidlib\Xuid;
use armorshard\xuidlib\XuidInterface;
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
use ReflectionException;
use UnexpectedValueException;

use function array_key_first;
use function is_string;
use function sprintf;
use function time;

final class PlayerDataApi {
    private PDO $db;
    private PDOStatement $selectXuidStmt;
    private PDOStatement $selectDataStmt;
    private PDOStatement $insertPlayerDataStmt;
    private PDOStatement $insertUsernameDataStmt;

    /**
     * Get the XUID last associated with the given username.
     *
     * @return ?XuidInterface The XUID or null if not found.
     *
     * @throws PlayerDataException When database operations fail.
     */
    public function getXuid(string $username): ?XuidInterface {
        try {
            $this->selectXuidStmt->execute([':username' => $username]);
            /** @var array<array<mixed>> */
            $rows = $this->selectXuidStmt->fetchAll(PDO::FETCH_ASSOC);
            if (($k = array_key_first($rows)) !== null) {
                return Xuid::fromInt(TsArray::getInt($rows[$k], 'xuid'));
            }
            return null;
        } catch (PDOException|OutOfBoundsException|UnexpectedValueException|InvalidArgumentException $e) {
            throw new PlayerDataException(
                sprintf('Failed to retrieve XUID for "%s": %s', $username, $e->getMessage()),
                previous: $e,
            );
        } finally {
            self::stfu($this->selectXuidStmt->closeCursor(...));
        }
    }

    /**
     * Get saved player data.
     *
     * @param XuidInterface|string $xuidOrUsername The XUID or username of the player.
     *
     * @return ?PlayerData The {@see PlayerData} object for the given player or null if
     * the player was never seen on the server.
     *
     * @throws PlayerDataException When database operations fail.
     */
    public function getPlayerData(XuidInterface|string $xuidOrUsername): ?PlayerData {
        if (is_string($xuidOrUsername)) {
            //username
            $xuid = $this->getXuid($xuidOrUsername)?->toInt();
            if ($xuid === null) {
                return null;
            }
        } else {
            //xuid
            $xuid = $xuidOrUsername->toInt();
        }
        try {
            $this->selectDataStmt->bindValue(':xuid', $xuid, PDO::PARAM_INT);
            $this->selectDataStmt->execute();
            /** @var array<array<mixed>> */
            $rows = $this->selectDataStmt->fetchAll(PDO::FETCH_ASSOC);
            if (($k = array_key_first($rows)) !== null) {
                $row = $rows[$k];
                return new PlayerData(
                    Xuid::fromInt(TsArray::getInt($row, 'xuid')),
                    TsArray::getString($row, 'username'),
                    TsArray::getInt($row, 'firstSeen'),
                    TsArray::getInt($row, 'lastSeen'),
                );
            }
            return null;
        } catch (PDOException|OutOfBoundsException|UnexpectedValueException|InvalidArgumentException $e) {
            throw new PlayerDataException(
                sprintf('Failed to get player data for "%s": %s', (string) $xuidOrUsername, $e->getMessage()),
                previous: $e,
            );
        } finally {
            self::stfu($this->selectDataStmt->closeCursor(...));
        }
    }

    /**
     * @param Closure(): mixed $f
     */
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
            . '(xuid INT NOT NULL PRIMARY KEY, username TEXT COLLATE NOCASE NOT NULL, firstSeen INT NOT NULL, lastSeen INT NOT NULL)',
        );
        $db->exec(
            'CREATE TABLE IF NOT EXISTS UsernameData (username TEXT COLLATE NOCASE NOT NULL PRIMARY KEY, xuid INTEGER NOT NULL)',
        );
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('PRAGMA synchronous=NORMAL');

        $this->selectXuidStmt = $db->prepare('SELECT xuid FROM UsernameData WHERE username = :username');
        $this->selectDataStmt = $db->prepare('SELECT * FROM PlayerData WHERE xuid = :xuid');
        $this->insertPlayerDataStmt = $db->prepare(
            'INSERT INTO PlayerData VALUES (:xuid, :username, :firstSeen, :lastSeen) '
            . 'ON CONFLICT(xuid) DO UPDATE SET username = :username, lastSeen = :lastSeen',
        );
        $this->insertUsernameDataStmt = $db->prepare('INSERT INTO UsernameData VALUES (:username, :xuid) '
        . 'ON CONFLICT(username) DO UPDATE SET xuid = :xuid');
        $this->db = $db;
    }

    /**
     * @internal Do not use in plugins.
     * @throws ReflectionException
     */
    public function registerEvents(PluginBase $plugin): void {
        $plugin
            ->getServer()
            ->getPluginManager()
            ->registerEvent(PlayerLoginEvent::class, $this->handleLogin(...), EventPriority::MONITOR, $plugin);
    }

    private function handleLogin(PlayerLoginEvent $ev): void {
        if (!$ev->getPlayer()->isAuthenticated()) {
            $this->logger->alert(sprintf(
                'Player "%s" is not authenticated. Data not saved.',
                $ev->getPlayer()->getName(),
            ));
            return;
        }
        try {
            $this->updatePlayerData(
                Xuid::fromDecString($ev->getPlayer()->getXuid()),
                $ev->getPlayer()->getName(),
                time(),
            );
        } catch (InvalidArgumentException $e) {
            $this->logger->alert(sprintf(
                'Unable to parse XUID "%s" for player "%s": %s',
                $ev->getPlayer()->getXuid(),
                $ev->getPlayer()->getName(),
                $e->getMessage(),
            ));
            $this->logger->logException($e);
        }
    }

    private function updatePlayerData(XuidInterface $xuid, string $username, int $time): void {
        try {
            $this->db->beginTransaction();

            $this->insertPlayerDataStmt->bindValue(':xuid', $xuid->toInt(), PDO::PARAM_INT);
            $this->insertPlayerDataStmt->bindValue(':username', $username, PDO::PARAM_STR);
            $this->insertPlayerDataStmt->bindValue(':firstSeen', $time, PDO::PARAM_INT);
            $this->insertPlayerDataStmt->bindValue(':lastSeen', $time, PDO::PARAM_INT);
            $this->insertPlayerDataStmt->execute();

            $this->insertUsernameDataStmt->bindValue(':xuid', $xuid->toInt(), PDO::PARAM_INT);
            $this->insertUsernameDataStmt->bindValue(':username', $username, PDO::PARAM_STR);
            $this->insertUsernameDataStmt->execute();

            $this->db->commit();
        } catch (PDOException $e) {
            self::stfu($this->db->rollBack(...));
            $this->logger->critical(sprintf(
                'Cannot update players.db (username="%s" xuid=%s): %s',
                $username,
                $xuid->toDecString(),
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
            $this->selectXuidStmt,
            $this->selectDataStmt,
            $this->insertPlayerDataStmt,
            $this->insertUsernameDataStmt,
            $this->db,
        );
    }
}
