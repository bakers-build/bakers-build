<?php

declare(strict_types=1);

namespace Drupal\bb_core\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\bb_core\Form\BbWorkspaceDeleteForm;
use Drupal\bb_core\Form\BbWorkspaceTransferForm;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\entity\EntityAccessControlHandler;
use Drupal\entity\EntityPermissionProvider;
use Drupal\entity\QueryAccess\QueryAccessHandler;
use Drupal\entity\Routing\DefaultHtmlRouteProvider;
use Drupal\bb_core\Form\BbWorkspaceForm;
use Drupal\bb_core\ListBuilder\BbWorkspaceListBuilder;
use Drupal\bb_core\RunLog\RunLogPolicy;
use Drupal\bb_core\Storage\BbWorkspaceStorageSchema;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;

/**
 * Represents a bakers.build workspace — the tenancy root.
 *
 * The workspace is the workspace: the object that says "this data belongs to
 * operator X and not to operator Y". It is registered as an OG group in
 * og.settings and carries the roles owner/admin/member/guest/app, which decide
 * which people exist for a workspace at all.
 *
 * Its `billing_profile` is not a move of bb_group's. Both exist, with the
 * same type and different meanings: contract or subscription at the top,
 * customer cost centre below.
 */
#[ContentEntityType(
  id: 'bb_workspace',
  label: new TranslatableMarkup('bakers.build workspace'),
  label_collection: new TranslatableMarkup('bakers.build workspaces'),
  label_singular: new TranslatableMarkup('bakers.build workspace'),
  label_plural: new TranslatableMarkup('bakers.build workspaces'),
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'label' => 'name', 'owner' => 'owner_user_id'],
  handlers: [
    'access' => EntityAccessControlHandler::class,
    // Narrowed to the account's OG read scope by
    // WorkspaceReadScopeSubscriber.
    'query_access' => QueryAccessHandler::class,
    'permission_provider' => EntityPermissionProvider::class,
    'storage_schema' => BbWorkspaceStorageSchema::class,
    'list_builder' => BbWorkspaceListBuilder::class,
    'form' => [
      'default' => BbWorkspaceForm::class,
      // The Settings surface: exists so `EntityForm::init()` picks the
      // `settings` form mode of the same name.
      'settings' => BbWorkspaceForm::class,
      'delete' => BbWorkspaceDeleteForm::class,
      'transfer' => BbWorkspaceTransferForm::class,
    ],
    // Only the delete route: /home lists and creates workspaces, Settings
    // edits one.
    'route_provider' => ['html' => DefaultHtmlRouteProvider::class],
  ],
  links: [
    'delete-form' => '/_workspace/{bb_workspace}/delete',
    'transfer-form' => '/_workspace/{bb_workspace}/transfer',
  ],
  admin_permission: 'administer bakers',
  base_table: 'bb_workspace',
)]
final class BbWorkspace extends BbContentEntityBase implements BbWorkspaceInterface, EntityOwnerInterface {

  // The owner field is defined in ::baseFieldDefinitions() with its own label
  // and default, so ownerBaseFieldDefinitions() is deliberately not called — it
  // would overwrite both.
  use EntityOwnerTrait;
  use BbNameTrait;
  use BbBaseFieldsTrait;

  /**
   * The UUID of the default workspace.
   *
   * Minted once and never changed afterwards: it — not the name — is the
   * anchor that lets DefaultWorkspace::ensure() find an existing default
   * workspace and do nothing on a second run.
   */
  public const DEFAULT_UUID = '2a92d03c-c4c6-41dc-b194-31aa299ed064';

  /**
   * The name the seeded default workspace is created with.
   *
   * Fixed rather than the site name: on an --existing-config install the
   * workspace is created before system.site is imported. Deliberately
   * generic: bb_core is a product-neutral module and may carry no customer
   * name.
   */
  public const DEFAULT_NAME = 'bakers';

  /**
   * The slug the seeded default workspace is pinned to.
   *
   * A literal rather than slugify(name): every product URL of the default
   * workspace starts with this segment, so fresh installs must agree on it
   * regardless of the site name. A hand-reslugged default workspace still
   * works; this only fixes the value a fresh install starts from.
   */
  public const DEFAULT_SLUG = 'bakers';

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['name'] = static::nameBaseFieldDefinition(0);
    // The public workspace handle: the first path segment of every product URL
    // Authored rather than derived from the name, because a
    // slug that followed a rename would silently rewrite every URL that
    // already exists. BbWorkspaceSlug carries the three rules that make a
    // value usable as a root segment — pattern, uniqueness, reserved words.
    $fields['slug'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Slug'))
      ->setDescription(new TranslatableMarkup('The workspace handle used as the first path segment of every product URL, for example bakers in /bakers/tickets.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 64)
      ->addConstraint('BbWorkspaceSlug')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayConfigurable('view', TRUE)
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 1]);
    $fields['description'] = static::descriptionBaseFieldDefinition(2);
    $fields['image'] = static::imageBaseFieldDefinition('workspace-images', 3);
    $fields['billing_profile'] = BaseFieldDefinition::create('map')
      ->setLabel(new TranslatableMarkup('Billing profile'));
    // The owning account, declared as the entity type's `owner` key so the
    // stock query-access handler can reason about it, exactly as on
    // bb_group. The default-value callback is not cosmetic: core marks the
    // column of an `owner` entity key NOT NULL, so a row created without one
    // would fail to save.
    $fields['owner_user_id'] = static::ownerBaseFieldDefinition();
    // Workspace half of RunLogPolicy. Editable only while the deployment flag
    // is on (AccessFenceHooks); a saved TRUE never outranks the flag.
    $fields[RunLogPolicy::WORKSPACE_FIELD] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Store agent run logs'))
      ->setDescription(new TranslatableMarkup('Upload and keep the agent transcript of each run in this workspace. Error messages of failed runs are kept either way. Turning this off stores no new transcripts and keeps existing ones.'))
      ->setDefaultValue(FALSE)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayOptions('form', [
        'type' => 'boolean_checkbox',
        'weight' => 4,
        'settings' => ['display_label' => TRUE],
      ]);
    // The workspace's own Headscale or Tailscale; runners join it. bakers
    // stores no VPN key, only this address.
    $fields['vpn_login_server'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('VPN login server'))
      ->setDescription(new TranslatableMarkup('The Headscale or Tailscale login server every runner of this workspace joins, for example https://vpn.example.org. Leave empty for no private network.'))
      ->setSetting('max_length', 255)
      ->addPropertyConstraints('value', [
        'Regex' => [
          'pattern' => '/^https:\/\/[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*(:[0-9]{1,5})?$/iD',
          'message' => 'The VPN login server is an https address with a host and an optional port only, for example https://vpn.example.org.',
        ],
      ])
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 5]);
    // Written by VpnSharing only. Set: this workspace is attached to that
    // one's network, and vpn_login_server is a copy of its address.
    $fields['vpn_network'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Owner of the shared private network'))
      ->setSetting('target_type', 'bb_workspace')
      ->setInternal(TRUE);
    $fields['vpn_sync_account'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Sync account of the shared private network'))
      ->setSetting('target_type', 'user')
      ->setInternal(TRUE);

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function setName(string $name): static {
    $this->set('name', $name);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getSlug(): string {
    return (string) $this->get('slug')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setSlug(string $slug): static {
    $this->set('slug', $slug);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getBillingProfile(): array {
    $value = $this->get('billing_profile')->first()?->getValue();
    return is_array($value) ? $value : [];
  }

}
