<?php

declare(strict_types=1);

namespace armorshard\simpleplayerdata;

use armorshard\xuidlib\Xuid;
use DateTimeImmutable;
use InvalidArgumentException;
use Override;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\player\Player;
use pocketmine\utils\TextFormat as C;

use function array_shift;
use function count;
use function sprintf;

final class PlayerDataCommand extends Command {
    public function __construct(
        private readonly PlayerDataApi $api,
    ) {
        parent::__construct(
            'playerdata',
            'Display player data',
            '/playerdata xuid <xuid> OR /playerdata username <username> OR /playerdata help',
        );
        $this->setPermission('simpleplayerdata.command.playerdata');
    }

    #[Override]
    public function execute(CommandSender $sender, string $commandLabel, array $args): void {
        $usage =
            'Usage:'
            . C::EOL
            . C::YELLOW
            . '/playerdata xuid <xuid>'
            . C::EOL
            . C::WHITE
            . '  Get player data from XUID'
            . C::EOL
            . C::YELLOW
            . '/playerdata username <username>'
            . C::EOL
            . C::WHITE
            . '  Get player data from username'
            . C::EOL
            . C::YELLOW
            . '/playerdata help'
            . C::WHITE
            . '  Display this message';
        $subcommand = array_shift($args) ?? 'help';
        switch ($subcommand) {
            case 'xuid':
                if (count($args) !== 1) {
                    $sender->sendMessage($usage);
                    return;
                }
                $xuidArg = $args[0];
                try {
                    $xuid = Xuid::fromDecString($xuidArg);
                } catch (InvalidArgumentException) {
                    $sender->sendMessage(C::RED . 'Unable to parse XUID');
                    return;
                }
                try {
                    $data = $this->api->getPlayerData($xuid);
                } catch (PlayerDataException $e) {
                    $sender->sendMessage(C::RED . $e->getMessage());
                    return;
                }
                if ($data === null) {
                    $sender->sendMessage(C::RED . 'Not found');
                    return;
                }
                $sender->sendMessage($this->formatData($data));
                break;
            case 'username':
                if (count($args) !== 1) {
                    $sender->sendMessage($usage);
                    return;
                }
                $usernameArg = $args[0];
                if (!Player::isValidUserName($usernameArg)) {
                    $sender->sendMessage(C::RED . 'Username is not valid');
                    return;
                }
                try {
                    $data = $this->api->getPlayerData($usernameArg);
                } catch (PlayerDataException $e) {
                    $sender->sendMessage(C::RED . $e->getMessage());
                    return;
                }
                if ($data === null) {
                    $sender->sendMessage(C::RED . 'Not found');
                    return;
                }
                $sender->sendMessage($this->formatData($data));
                break;
            default:
                $sender->sendMessage($usage);
                break;
        }
    }

    private function formatData(PlayerData $data): string {
        return (
            C::LIGHT_PURPLE
            . '--- Player data: ---'
            . C::EOL
            . C::YELLOW
            . 'Xuid: '
            . C::WHITE
            . $data->xuid->toDecString()
            . C::EOL
            . C::YELLOW
            . 'Username: '
            . C::WHITE
            . $data->username
            . C::EOL
            . C::YELLOW
            . 'First seen: '
            . C::WHITE
            . $this->formatTimestamp($data->firstSeen)
            . C::EOL
            . C::YELLOW
            . 'Last seen: '
            . C::WHITE
            . $this->formatTimestamp($data->lastSeen)
        );
    }

    private function formatTimestamp(int $t): string {
        return new DateTimeImmutable(sprintf('@%d', $t))->format('Y-m-d H:i:s e');
    }
}
