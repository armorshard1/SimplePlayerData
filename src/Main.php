<?php

declare(strict_types=1);

namespace armorshard\simpleplayerdata;

use Override;
use PDOException;
use pocketmine\plugin\DisablePluginException;
use pocketmine\plugin\PluginBase;
use pocketmine\ServerProperties;
use pocketmine\YmlServerProperties;
use ReflectionException;
use Symfony\Component\Filesystem\Path;

use function sprintf;

final class Main extends PluginBase {
    private PlayerDataApi $api;

    public function getApi(): PlayerDataApi {
        return $this->api;
    }

    /**
     * @throws DisablePluginException
     * @throws PDOException
     */
    #[Override]
    protected function onLoad(): void {
        if (!$this->getServer()->requiresAuthentication()) {
            $this->getLogger()->emergency(sprintf('Server property "%s" is disabled', ServerProperties::XBOX_AUTH));
            $this->getLogger()->emergency(sprintf('%s assumes all players are authenticated', $this->getName()));
            throw new DisablePluginException();
        }
        if ($this->getServer()->shouldSavePlayerData()) {
            $this->getLogger()->warning(sprintf(
                'Server property "%s" is enabled',
                YmlServerProperties::PLAYER_SAVE_PLAYER_DATA,
            ));
            $this->getLogger()->warning('Disable it from the pocketmine.yml file');
        }
        $this->api = new PlayerDataApi(Path::join($this->getDataFolder(), 'players-v2.db'), $this->getLogger());
    }

    /**
     * @throws ReflectionException
     */
    #[Override]
    protected function onEnable(): void {
        $this->getServer()->getCommandMap()->register($this->getName(), new PlayerDataCommand($this->api));
        $this->api->registerEvents($this);
    }

    #[Override]
    protected function onDisable(): void {
        if (isset($this->api)) {
            $this->api->close();
            unset($this->api);
        }
    }
}
