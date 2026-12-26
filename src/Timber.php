<?php
namespace verbb\timber;

use verbb\timber\base\PluginTrait;
use verbb\timber\helpers\LogFiles;
use verbb\timber\integrations\LogMcpTools;
use verbb\timber\models\Settings;
use verbb\timber\utilities\LogUtility;

use Craft;
use craft\base\Plugin;
use craft\enums\CmsEdition;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\UrlHelper;
use craft\services\Mcp;
use craft\services\UserPermissions;
use craft\services\Utilities;
use craft\web\UrlManager;

use yii\base\Event;

class Timber extends Plugin
{
    // Properties
    // =========================================================================

    public bool $hasCpSettings = true;
    public string $schemaVersion = '1.0.0';


    // Traits
    // =========================================================================

    use PluginTrait;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        self::$plugin = $this;

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->_registerCpRoutes();
            $this->_registerUtilities();
        }

        if (Craft::$app->edition !== CmsEdition::Solo) {
            $this->_registerPermissions();
        }

        $this->_registerMcpSupport();
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('timber/settings'));
    }


    // Protected Methods
    // =========================================================================

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }


    // Private Methods
    // =========================================================================

    private function _registerUtilities(): void
    {
        Event::on(Utilities::class, Utilities::EVENT_REGISTER_UTILITIES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = LogUtility::class;
        });
    }

    private function _registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['timber'] = 'timber/plugin/settings';
            $event->rules['timber/settings'] = 'timber/plugin/settings';
        });
    }

    private function _registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $nested = [];
            $warning = Craft::t('timber', 'Logs can hold personal data and sign-in details. Timber hides passwords, tokens and other sensitive values from anyone who isn’t an admin, but it can’t recognize every one.');

            foreach (LogFiles::discoverStems() as $stem) {
                $nested[LogFiles::viewPermission($stem)] = [
                    'label' => Craft::t('timber', 'View “{file}” logs', ['file' => $stem]),
                    'warning' => $warning,
                ];
            }

            $event->permissions[] = [
                'heading' => Craft::t('timber', 'Timber'),
                'permissions' => [
                    'timber-viewLogs' => [
                        'label' => Craft::t('timber', 'View all log files'),
                        'info' => Craft::t('timber', 'Includes log files created later. Leave this unchecked and enable specific files to restrict a user group.'),
                        'warning' => $warning,
                    ],
                ] + $nested + [
                    'timber-download' => ['label' => Craft::t('timber', 'Download logs')],
                    'timber-delete' => ['label' => Craft::t('timber', 'Delete logs')],
                ],
            ];
        });
    }

    private function _registerMcpSupport(): void
    {
        // Craft's MCP server arrived in 5.12, after Timber's minimum Craft version. Registering for console
        // requests too makes the tools available over the local `mcp/serve` server.
        if (class_exists(Mcp::class)) {
            Event::on(Mcp::class, Mcp::EVENT_REGISTER_CAPABILITY_TYPES, function(RegisterComponentTypesEvent $event) {
                $event->types[] = LogMcpTools::class;
            });
        }
    }
}
