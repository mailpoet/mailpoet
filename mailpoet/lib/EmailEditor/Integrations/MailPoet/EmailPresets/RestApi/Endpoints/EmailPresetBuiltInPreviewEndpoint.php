<?php declare(strict_types = 1);

namespace MailPoet\EmailEditor\Integrations\MailPoet\EmailPresets\RestApi\Endpoints;

use MailPoet\API\REST\ApiException;
use MailPoet\API\REST\Request;
use MailPoet\API\REST\Response;
use MailPoet\Validator\Builder;

class EmailPresetBuiltInPreviewEndpoint extends EmailPresetsEndpoint {
  public function handle(Request $request): Response {
    $rendered = $this->controller->renderBuiltIn($this->getBuiltInPreset($request));
    if ($rendered === null) {
      throw new ApiException(__('The preview could not be created.', 'mailpoet'), 500, 'mailpoet_email_preset_preview_failed');
    }
    return new Response([
      'subject' => $rendered['subject'],
      'html' => $rendered['html'],
    ]);
  }

  public static function getRequestSchema(): array {
    return [
      'name' => Builder::string()->required(),
    ];
  }
}
