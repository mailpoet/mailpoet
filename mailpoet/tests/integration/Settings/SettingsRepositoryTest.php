<?php declare(strict_types = 1);

namespace MailPoet\Test\Settings;

use MailPoet\Entities\SettingEntity;
use MailPoet\Settings\SettingsRepository;
use MailPoet\Test\DataFactories\StoredObject;
use MailPoetTest;

class SettingsRepositoryTest extends MailPoetTest {
  public function testItFetchesAlwaysFreshData(): void {
    $repository = $this->diContainer->get(SettingsRepository::class);

    $setting = new SettingEntity();
    $setting->setName('name');
    $setting->setValue('value');
    $this->entityManager->persist($setting);
    $this->entityManager->flush();

    $this->assertSame('value', $setting->getValue());
    $this->entityManager->createQueryBuilder()
      ->update(SettingEntity::class, 's')
      ->set('s.value', ':value')
      ->where('s.name = :name')
      ->setParameter('value', 'new value')
      ->setParameter('name', 'name')
      ->getQuery()
      ->execute();
    $this->assertSame('value', $setting->getValue());

    $newSetting = $repository->findOneByName('name');
    $this->assertSame($setting, $newSetting);
    $this->assertSame('new value', $setting->getValue());
    $this->assertSame('new value', $newSetting->getValue());
  }

  public function testUpdateRefreshesExistingData(): void {
    $repository = $this->diContainer->get(SettingsRepository::class);

    $setting = new SettingEntity();
    $setting->setName('name');
    $setting->setValue('value');
    $this->entityManager->persist($setting);
    $this->entityManager->flush();

    $this->assertSame('value', $setting->getValue());
    $repository->createOrUpdateByName('name', 'new value');
    $this->assertSame('new value', $setting->getValue());
  }

  public function testItLoadsStoredArrayAsPlainData(): void {
    StoredObject::$restoredCount = 0;
    $settingsTable = $this->entityManager->getClassMetadata(SettingEntity::class)->getTableName();
    $this->connection->executeStatement(
      "INSERT INTO $settingsTable (name, value) VALUES (?, ?)",
      ['name', serialize(['text' => 'kept', 'number' => 5, 'item' => new StoredObject()])]
    );

    $setting = $this->diContainer->get(SettingsRepository::class)->findOneByName('name');

    $this->assertInstanceOf(SettingEntity::class, $setting);
    $value = $setting->getValue();
    $this->assertIsArray($value);
    $this->assertSame('kept', $value['text']);
    $this->assertSame(5, $value['number']);
    $this->assertSame(0, StoredObject::$restoredCount);
  }

  public function testItReturnsSerializedLookingTextAsTheSameText(): void {
    $repository = $this->diContainer->get(SettingsRepository::class);

    $repository->createOrUpdateByName('name', 'a:1:{s:3:"key";s:5:"value";}');

    $setting = $repository->findOneByName('name');
    $this->assertInstanceOf(SettingEntity::class, $setting);
    $this->assertSame('a:1:{s:3:"key";s:5:"value";}', $setting->getValue());
  }

  public function testEntityReturnsSerializedLookingTextAsTheSameText(): void {
    $setting = new SettingEntity();

    $setting->setValue('a:1:{s:3:"key";s:5:"value";}');

    $this->assertSame('a:1:{s:3:"key";s:5:"value";}', $setting->getValue());
  }
}
