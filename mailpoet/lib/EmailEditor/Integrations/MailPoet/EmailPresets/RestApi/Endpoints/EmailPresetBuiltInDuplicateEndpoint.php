<?php declare(strict_types = 1);

namespace MailPoet\EmailEditor\Integrations\MailPoet\EmailPresets\RestApi\Endpoints;

use MailPoet\API\REST\Request;
use MailPoet\API\REST\Response;
use MailPoet\Validator\Builder;

class EmailPresetBuiltInDuplicateEndpoint extends EmailPresetsEndpoint {
  public function handle(Request $request): Response {
    return $this->presetResponse($this->controller->duplicateBuiltIn($this->getBuiltInPreset($request)));
  }

  public static function getRequestSchema(): array {
    return [
      'name' => Builder::string()->required(),
    ];
  }
}
