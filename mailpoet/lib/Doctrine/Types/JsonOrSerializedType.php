<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Doctrine\Types;

use MailPoetVendor\Doctrine\DBAL\Platforms\AbstractPlatform;

class JsonOrSerializedType extends JsonType {
  const NAME = 'json_or_serialized';

  public function convertToPHPValue($value, AbstractPlatform $platform) {
    if ($value === null) {
      return null;
    }

    if (is_resource($value)) {
      $value = stream_get_contents($value);
    }

    if (is_string($value) && is_serialized($value)) {
      return unserialize($value, ['allowed_classes' => false]);
    }
    return parent::convertToPHPValue($value, $platform);
  }

  public function getName() {
    return self::NAME;
  }
}
