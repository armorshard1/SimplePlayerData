<?php

declare(strict_types=1);

namespace armorshard\simpleplayerdata;

use armorshard\xuidlib\Xuid;
use armorshard\xuidlib\XuidInterface;
use Exception;
use Logger;
use PDO;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\BeforeClass;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use ReflectionProperty;
use SimpleLogger;
use Symfony\Component\Filesystem\Path;

class PlayerDataApiTest extends TestCase {
    private static string $dir;
    private static string $path;
    private static Logger $logger;
    private PlayerDataApi $api;
    private PDO $db;

    #[BeforeClass]
    public static function setPathAndLogger(): void {
        self::$dir = self::tempdir(new ReflectionClass(self::class)->getShortName());
        self::$path = Path::join(self::$dir, 'players.db');
        self::$logger = new class extends SimpleLogger {
            public function log($level, $message) {}
        };
    }

    #[Before]
    public function setApi(): void {
        $this->api = new PlayerDataApi(self::$path, self::$logger);
        $this->db = new ReflectionProperty($this->api::class, 'db')->getValue($this->api);
    }

    #[After(20)]
    public function closeApi(): void {
        $this->api->close();
        unset($this->db, $this->api);
    }

    #[After(10)]
    public function deleteDb(): void {
        unlink(self::$path);
    }

    #[AfterClass]
    public static function deletePath(): void {
        self::rrmdir(self::$dir);
    }

    public function testCreatesDatabaseFile(): void {
        $this->assertTrue(is_file(self::$path));
    }

    public function testCreatesEntriesOnFirstLogin(): void {
        $xuid = Xuid::fromInt(123);
        $username = 'test';
        new ReflectionClass($this->api)
            ->getMethod('updatePlayerData')
            ->invoke($this->api, $xuid, $username, time());

        $this->assertTrue($this->api->getXuid($username)?->equals($xuid));
        $this->assertSame($this->api->getPlayerData($xuid)?->username, $username);
    }

    public function testUpdatesEntriesOnNewUsername(): void {
        $xuid = Xuid::fromInt(123);
        $username = 'test';
        $this->updatePlayerData($xuid, $username, time());

        $newUsername = 'test2';
        $this->updatePlayerData($xuid, $newUsername, time());

        $this->assertTrue($this->api->getXuid($newUsername)?->equals($xuid));
        $this->assertSame($this->api->getPlayerData($xuid)?->username, $newUsername);
    }

    public function testReturnsCorrectDataEntry(): void {
        $xuid = Xuid::fromInt(123);
        $username = 'test';
        $this->updatePlayerData($xuid, $username, time());

        $xuid = Xuid::fromInt(123);
        $username = 'test2';
        $this->updatePlayerData($xuid, $username, time());

        $xuid = Xuid::fromInt(1234);
        $username = 'test3';
        $this->updatePlayerData($xuid, $username, time());

        $this->assertTrue($this->api->getXuid($username)?->equals($xuid));
        $this->assertSame($this->api->getPlayerData($xuid)?->username, $username);
    }

    public function testHugeNumberSurvivesDbRoundtrip(): void {
        $xuid = Xuid::fromHexString('ffffffffffffffff');
        $username = 'test';
        $this->updatePlayerData($xuid, $username, time());

        $this->assertSame($xuid->toInt(), -1);
        $this->assertTrue($this->api->getPlayerData('test')?->xuid->equals($xuid));
    }

    private function updatePlayerData(XuidInterface $xuid, string $username, int $time): void {
        $stmt = $this->db->prepare(
            'INSERT INTO PlayerData VALUES (:xuid, :username, :firstSeen, :lastSeen) '
            . 'ON CONFLICT(xuid) DO UPDATE SET username = :username, lastSeen = :lastSeen',
        );
        $stmt->bindValue(':xuid', $xuid->toInt(), PDO::PARAM_INT);
        $stmt->bindValue(':username', $username, PDO::PARAM_STR);
        $stmt->bindValue(':firstSeen', $time, PDO::PARAM_INT);
        $stmt->bindValue(':lastSeen', $time, PDO::PARAM_INT);
        $stmt->execute();

        $stmt2 = $this->db->prepare('INSERT INTO UsernameData VALUES (:username, :xuid) '
        . 'ON CONFLICT(username) DO UPDATE SET xuid = :xuid');
        $stmt2->bindValue(':username', $username, PDO::PARAM_STR);
        $stmt2->bindValue(':xuid', $xuid->toInt(), PDO::PARAM_INT);
        $stmt2->execute();
    }

    private static function tempdir(string $prefix, int $mode = 0o700) {
        do {
            $path = Path::join(sys_get_temp_dir(), $prefix . Uuid::uuid4()->toString());
        } while (!mkdir($path, $mode));
        return $path;
    }

    private static function rrmdir(string $src) {
        $dir = opendir($src);
        while (false !== ($file = readdir($dir))) {
            if ($file !== '.' && $file !== '..') {
                $full = $src . '/' . $file;
                if (is_dir($full)) {
                    self::rrmdir($full);
                } else {
                    unlink($full);
                }
            }
        }
        closedir($dir);
        rmdir($src);
    }
}
