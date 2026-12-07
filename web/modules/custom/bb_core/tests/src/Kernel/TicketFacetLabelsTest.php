<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Entity\BbVocabulary;
use Drupal\search_api\Entity\Index;
use Drupal\user\UserInterface;
use Drupal\views\Plugin\views\exposed_form\ExposedFormPluginInterface;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * A facet reads by the label the rest of the product reads by, not by its id.
 *
 * WHY THIS IS NOT A FIX TO THE INDEX. `labels`, `assignee_user_id`,
 * `conductor_id`, `project_id`, `group_id` and `priority` index over target ids
 * and machine names, which is what makes them filterable at all — an index over
 * entity labels would put a renamed label into the URL and break every shared
 * link the moment someone renames a term. So the id stays the value and the
 * label is resolved where the display is built.
 *
 * IT ASSERTS THE RENDERED ROW AND THE RENDERED CHIP, keyed by the value the
 * control still submits. Asserting an intermediate array is exactly the wrong
 * level here: the defect class is a value that looks right one layer down, and
 * the pairing of `data-value` with the row's visible text is the only reading
 * that states both halves at once — the operator sees `bug`, the URL carries
 * `2`.
 *
 * THE TWO SURFACES ARE ASSERTED AGAINST EACH OTHER, not against two hand-typed
 * expectations. The option row and the pill come from one resolver, and the
 * test that proves it is the one comparing them: a pill and a row that
 * disagree about what a value is called is a defect no per-surface assertion
 * can see.
 */
#[Group('bb_core')]
final class TicketFacetLabelsTest extends KernelTestBase {

  /**
   * The display these assertions render.
   *
   * IT WAS `block_1` UNTIL 2026-09-04. The human deleted the list controller
   * and gave the tickets view its route back, so the view has ONE display that
   * is not `default`: the page display at `_workspace/%bb_workspace/tickets`.
   * A block display that nothing placed went with the controller.
   */
  private const DISPLAY_ID = 'page_1';

  /**
   * The route argument the display is executed with.
   *
   * NOT DECORATION. The page display's path carries a named placeholder, so
   * `ViewExecutable::hasUrl()` is TRUE and `ViewsExposedForm` builds the form
   * action from `$view->getUrl()`. With no arguments Views substitutes `*` for
   * `{bb_workspace}`, the route's slug requirement rejects it, and generating
   * the URL throws `InvalidParameterException`.
   */
  private const WORKSPACE_SLUG = 'bakers';

  /**
   * The public tail of the display these assertions render.
   *
   * `page_1` MOVED DOWN ONE SEGMENT ON 2026-09-04. The human decided that a
   * filtered variant of the ticket list is a Views DISPLAY with real filters
   * rather than the same display reached with facet defaults, so the scoped
   * `my_work` display took `/{workspace}/tickets` — the nav home — and the full
   * find-a-ticket table this file renders is `/{workspace}/tickets/all`.
   */
  private const PATH = '/tickets/all';

  use UserCreationTrait;
  use ProjectsViewTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'field', 'options', 'text', 'filter', 'link', 'entity',
    'og', 'state_machine', 'views', 'search_api', 'search_api_db',
    'better_exposed_filters', 'facets', 'facets_exposed_filters',
    // The view still carries its `views_filters_summary` header area and
    // names the module in `dependencies.module`, so the optional config
    // installer refuses the view without it — the symptom is "The tickets
    // view is not installed".
    'views_filters_summary',
    'ui_patterns',
    // `display_builder_views` ships the SCHEMA for the page display's
    // `display_builder` extender (BB-413, 2026-09-04). Without the module
    // `views.view.tickets` will not INSTALL at all: `ConfigSchemaChecker`
    // rejects `display_extenders.display_builder` as "missing schema", and
    // strict config schema is on by default in every Kernel test.
    'display_builder', 'ui_patterns_views', 'display_builder_views',
    'bb_core',
  ];

  /**
   * The label term the labelled ticket carries.
   */
  private ContentEntityInterface $label;

  /**
   * The project every ticket belongs to.
   */
  private ContentEntityInterface $project;

  /**
   * The group that project belongs to.
   */
  private ContentEntityInterface $group;

  /**
   * The account one ticket is assigned to.
   */
  private UserInterface $assignee;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_workspace', 'bb_group', 'bb_project',
      'bb_ticket', 'bb_run', 'bb_comment', 'bb_term', 'search_api_task',
    ] as $entity_type_id) {
      $this->installEntitySchema($entity_type_id);
    }
    // Without the tracker's own table nothing is ever tracked and indexItems()
    // answers 0 with no error at all.
    $this->installSchema('search_api', ['search_api_item']);
    $this->installConfig(['user', 'search_api', 'views']);
    // The label vocabulary belongs to the recipe, which a Kernel test does not
    // apply, so the fixture creates it.
    BbVocabulary::create(['id' => 'label', 'label' => 'bakers.build labels'])->save();
    $this->container->get('entity_type.bundle.info')->clearCachedBundles();
    $this->container->get('typed_data_manager')->clearCachedDefinitions();
    // The display builder profile the view's extender names. It lives in
    // `display_builder/config/optional`, so a module install does not create it
    // and the extender would fall back to the un-built view.
    $this->container->get('config.installer')
      ->installOptionalConfig(NULL, ['module' => 'display_builder']);
    $this->container->get('config.installer')
      ->installOptionalConfig(NULL, ['module' => 'bb_core']);
    // The tickets view left config/optional for its two homes on BB-315, so
    // the optional sweep above no longer creates it — install the recipe copy.
    $this->installShippedView('views.view.tickets');
    $this->container->get('router.builder')->rebuild();
    // Without the theme the component id does not resolve at all — and it has
    // to be the DEFAULT theme, not merely installed. Measured on 2026-09-04:
    // with `core` active the exposed form does not render its `option_picker`
    // components, `FilterPluginBase::acceptExposedInput()` never runs and the
    // facets filter's `value` stays `[]` while the query is still narrowed
    // from the raw request.
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    // The canvas the page display composes. A Kernel test does not run
    // `hook_install()`, so `display_builder_views_install()` — the only thing
    // that appends `display_builder` to `views.settings` › `display_extenders`
    // — never fires, and the display renders with no canvas at all. The value
    // is read from `config/sync`, which is what the CIM path installs, so this
    // fails if the repository stops shipping it.
    $shipped = Yaml::parseFile(dirname(__DIR__, 7) . '/config/sync/views.settings.yml');
    self::assertIsArray($shipped);
    self::assertContains('display_builder', $shipped['display_extenders'] ?? []);
    $this->config('views.settings')
      ->set('display_extenders', $shipped['display_extenders'])
      ->save();

    $this->seed();
  }

  /**
   * Three tickets spread across every facet's values, all indexed.
   */
  private function seed(): void {
    // `administer bakers` bypasses the read scope, so this fixture is about the
    // labels rather than about tenancy — which TicketIndexReadScopeTest owns.
    // It deliberately does NOT grant `access user profiles`: no role on a real
    // bakers.build site has it, so a fixture that granted it would test a world
    // that does not exist and would hide whether the assignee facet is
    // readable.
    $account = $this->createUser(['administer bakers', 'view bb_ticket']);
    self::assertInstanceOf(UserInterface::class, $account);
    $this->setCurrentUser($account);

    $assignee = $this->createUser([], 'ada');
    self::assertInstanceOf(UserInterface::class, $assignee);
    $this->assignee = $assignee;

    $workspace = $this->create('bb_workspace', ['name' => 'bakers.build', 'slug' => 'bakers']);
    $this->group = $this->create('bb_group', [
      'name' => 'Platform',
      'workspace_id' => $workspace->id(),
    ]);
    $this->project = $this->create('bb_project', [
      'name' => 'Wiring',
      'key' => 'wire',
      'group_id' => $this->group->id(),
    ]);
    $this->label = $this->create('bb_term', [
      'vid' => 'label',
      'name' => 'bug',
      'workspace_id' => $workspace->id(),
    ]);

    $tickets = [
      ['state' => 'working', 'workflow' => 'bb_work', 'priority' => 1],
      ['state' => 'review', 'workflow' => 'bb_work', 'priority' => 2],
      ['state' => 'plan', 'workflow' => 'bb_work', 'priority' => 3],
    ];
    foreach ($tickets as $i => $values) {
      $this->create('bb_ticket', $values + [
        'title' => 'Ticket ' . $values['state'],
        'project_id' => $this->project->id(),
        'assignee_user_id' => $i === 0 ? $this->assignee->id() : NULL,
        'labels' => $i === 0 ? [$this->label->id()] : [],
      ]);
    }

    $index = Index::load('bb_tickets');
    self::assertNotNull($index);
    self::assertSame(
      3,
      $index->indexItems(),
      'All three tickets must be in the index, or an empty facet proves nothing.',
    );
  }

  /**
   * Creates and saves an entity of the given type.
   *
   * @param string $entity_type_id
   *   The entity type id.
   * @param array<string, mixed> $values
   *   The field values.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   *   The saved entity.
   */
  private function create(string $entity_type_id, array $values): ContentEntityInterface {
    $entity = $this->container->get('entity_type.manager')
      ->getStorage($entity_type_id)
      ->create($values);
    self::assertInstanceOf(ContentEntityInterface::class, $entity);
    $entity->save();
    return $entity;
  }

  /**
   * Executes the view against the query a browser would produce.
   *
   * @param array<string, mixed> $query
   *   The raw query string.
   *
   * @return \Drupal\views\ViewExecutable
   *   The executed view.
   */
  private function executedView(array $query): ViewExecutable {
    $view = Views::getView('tickets');
    self::assertInstanceOf(ViewExecutable::class, $view);
    self::assertTrue($view->setDisplay(self::DISPLAY_ID));
    // HANDED OVER DIRECTLY since 2026-09-04. `TicketFilterSet::chosen()`
    // used to narrow this first and the class is deleted; the value-less-entry
    // guard that replaced it went too (2026-09-05), because nothing this
    // screen renders can submit a value-less entry. Every query below states
    // a real value.
    $view->setExposedInput($query);
    $view->preExecute([self::WORKSPACE_SLUG]);
    $view->execute(self::DISPLAY_ID);
    return $view;
  }

  /**
   * One facet's RENDERED option rows, as submitted value => visible text.
   *
   * The pairing is the assertion's whole point: the key is what the control
   * submits and the value is what the operator reads, so a test on it cannot
   * pass by having quietly changed the URL.
   *
   * @param string $identifier
   *   The facet's exposed identifier, which is also its name in the URL.
   *
   * @return array<string, string>
   *   Submitted value => the row's rendered label.
   */
  private function renderedRows(string $identifier): array {
    $view = $this->executedView([]);
    $exposed_form = $view->display_handler->getPlugin('exposed_form');
    self::assertInstanceOf(ExposedFormPluginInterface::class, $exposed_form);
    // TRUE is the `$block` parameter: the island places the form in the canvas
    // `filters` slot rather than above the table (spec D5, F8).
    $form = $exposed_form->renderExposedForm(TRUE);
    self::assertArrayHasKey(
      $identifier,
      $form,
      sprintf('Facet %s is not in the exposed form.', $identifier),
    );

    $html = (string) $this->container->get('renderer')
      ->renderInIsolation($form[$identifier]);
    $document = new \DOMDocument();
    // The fragment is not a document, and the theme's class attributes are not
    // HTML the parser has an opinion worth hearing about.
    @$document->loadHTML('<div>' . $html . '</div>');
    $xpath = new \DOMXPath($document);

    $rows = [];
    foreach ($this->elements($xpath, '//li[@data-value]') as $row) {
      $labels = $this->elements($xpath, './/span[contains(@class, "option-list__label")]', $row);
      $label = $labels === [] ? '' : $labels[0]->textContent;
      $rows[$row->getAttribute('data-value')] = trim($label);
    }
    return $rows;
  }

  /**
   * The elements one XPath expression selects.
   *
   * @param \DOMXPath $xpath
   *   The XPath evaluator.
   * @param string $expression
   *   The expression.
   * @param \DOMElement|null $context
   *   The context node, or NULL for the whole document.
   *
   * @return array<int, \DOMElement>
   *   The elements, in document order.
   */
  private function elements(\DOMXPath $xpath, string $expression, ?\DOMElement $context = NULL): array {
    $nodes = $xpath->query($expression, $context);
    self::assertInstanceOf(\DOMNodeList::class, $nodes, 'The XPath expression is invalid.');

    $elements = [];
    foreach ($nodes as $node) {
      if ($node instanceof \DOMElement) {
        $elements[] = $node;
      }
    }
    return $elements;
  }

  /**
   * The screen one query string renders, the way a request renders it.
   *
   * IT RENDERS THE WHOLE DISPLAY FROM A REQUEST, and every part of that is a
   * measured requirement rather than tidiness: a filter's `$filter->value` is
   * populated only by the exposed FORM, while
   * `FacetsFilter::getActiveFacetValues()` reads the raw request.
   * `buildRenderable()` against a pushed request drives both halves the way
   * `ViewPageController` does.
   *
   * @param string $query
   *   The query string, without a leading `?`.
   *
   * @return string
   *   The rendered screen.
   */
  private function screenFor(string $query): string {
    $request = Request::create('/' . self::WORKSPACE_SLUG . self::PATH . '?' . $query);
    // The exposed form is a real form and `FormBuilder` reads the session for
    // its token; carrying the harness's session over is what makes this the
    // same kind of request a browser sends. The route match comes with it,
    // because the forms' addresses are built from `path('<current>')`.
    $current = $this->container->get('request_stack')->getCurrentRequest();
    if ($current !== NULL && $current->hasSession()) {
      $request->setSession($current->getSession());
    }
    else {
      $request->setSession(new Session(new MockArraySessionStorage()));
    }
    $request->attributes->add(
      $this->container->get('router')->matchRequest($request)
    );
    $this->container->get('request_stack')->push($request);
    try {
      $view = Views::getView('tickets');
      self::assertInstanceOf(ViewExecutable::class, $view);
      $build = $view->buildRenderable(self::DISPLAY_ID, [self::WORKSPACE_SLUG]);

      return (string) $this->container->get('renderer')->renderInIsolation($build);
    }
    finally {
      $this->container->get('request_stack')->pop();
    }
  }

  /**
   * What the filter pills state, off a rendered screen.
   *
   * Since BAKERS-466 the chosen values read on the pills themselves
   * (`State · Working`); the list shows no chip strip any more.
   *
   * @param string $html
   *   The rendered screen.
   *
   * @return string
   *   Every picker trigger's text and aria-label, whitespace-collapsed.
   */
  private function pillText(string $html): string {
    $document = new \DOMDocument();
    @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
    $text = [];
    foreach ((new \DOMXPath($document))->query('//button[@data-option-picker-trigger]') ?: [] as $button) {
      if ($button instanceof \DOMElement) {
        $text[] = $button->textContent . ' ' . $button->getAttribute('aria-label');
      }
    }
    return trim((string) preg_replace('/\s+/', ' ', implode(' ', $text)));
  }

  /**
   * The label the option row for one value reads, off a rendered screen.
   *
   * SCOPED TO ITS OWN FACET (BB-416). A raw `data-value` is not unique
   * across facets — the `owner` facet's uid and the `priority` facet's level
   * can both literally read `1` — so a search over every `<li>` in the whole
   * screen can return the FIRST match in document order regardless of which
   * facet the caller meant. `option_picker.twig` gives each facet's PANEL,
   * where the `<li>` rows actually live, the id `filter-<identifier>__panel`
   * (`picker_id ~ '__panel'`, `option_picker.twig:93-94`, with `picker_id`
   * set from `BbOptionPickerWidget.php:279`'s `id="filter-<key>"`); the
   * `filter-<identifier>` id itself sits on the trigger BUTTON, a sibling of
   * the panel rather than an ancestor of its rows, so the panel id is the one
   * that actually scopes them.
   *
   * @param string $html
   *   The rendered screen.
   * @param string $identifier
   *   The facet's exposed identifier, which is also its filter widget id.
   * @param string $value
   *   The value the row submits.
   *
   * @return string|null
   *   The row's visible text, or NULL when no row carries that value.
   */
  private function rowLabelIn(string $html, string $identifier, string $value): ?string {
    $document = new \DOMDocument();
    @$document->loadHTML($html);
    $xpath = new \DOMXPath($document);

    $scopes = $this->elements($xpath, sprintf('//*[@id="filter-%s__panel"]', $identifier));
    self::assertNotSame([], $scopes, sprintf('No filter panel carries id="filter-%s__panel".', $identifier));

    foreach ($this->elements($xpath, './/li[@data-value]', $scopes[0]) as $row) {
      if ($row->getAttribute('data-value') !== $value) {
        continue;
      }
      $labels = $this->elements($xpath, './/span[contains(@class, "option-list__label")]', $row);

      return $labels === [] ? '' : trim($labels[0]->textContent);
    }

    return NULL;
  }

  /**
   * Every entity-reference facet reads by the referenced entity's label.
   *
   * `group` is in this list on purpose: it reaches bb_group through the
   * project rather than through the ticket, so it is the one facet whose label
   * cannot be found on bb_ticket at all.
   */
  public function testTheEntityFacetsReadTheReferencedLabel(): void {
    self::assertSame(
      'ada',
      $this->renderedRows('assignee')[(string) $this->assignee->id()] ?? NULL,
      'A uid is not a person a reader can recognise.',
    );
    self::assertSame(
      'Wiring',
      $this->renderedRows('project')[(string) $this->project->id()] ?? NULL,
    );
    self::assertSame(
      'Platform',
      $this->renderedRows('group')[(string) $this->group->id()] ?? NULL,
      'group_id traverses the project, so its label is the one facet not on the ticket.',
    );
    self::assertSame(
      'bug',
      $this->renderedRows('label')[(string) $this->label->id()] ?? NULL,
    );
  }

  /**
   * The submitted value is still the id, so a rename cannot break a link.
   */
  public function testTheSubmittedValueIsStillTheId(): void {
    self::assertArrayHasKey(
      (string) $this->label->id(),
      $this->renderedRows('label'),
      'Resolving the display label must not move the label into the URL.',
    );
    self::assertArrayHasKey('working', $this->renderedRows('state'));
  }

  /**
   * A value nothing resolves stays named and removable on its pill.
   *
   * The query is still narrowed by a dangling reference (`FacetsFilter` reads
   * the raw request); `BbOptionPickerWidget::withChosenRows()` keeps the value
   * as a row named by what was submitted, so the filter is never stuck.
   */
  public function testAnIdNothingResolvesStaysNamedAndRemovable(): void {
    self::assertStringContainsString(
      'Currently 999999.',
      $this->pillText($this->screenFor('label[]=999999')),
      'The pill states the value it filters by, so it can be cleared.',
    );
  }

  /**
   * A chosen value no ticket carries reads by its label, not its raw value.
   *
   * No ticket is in qualification, so the facet returns no result to label it;
   * the facet's own build processors label the row instead (BAKERS-466).
   */
  public function testChosenValueWithoutResultsReadsByItsLabel(): void {
    $html = $this->screenFor('state[]=qualification');
    self::assertStringContainsString('Currently Qualification.', $this->pillText($html));
    // Its chip stays too, so the filter that emptied the list can be removed.
    self::assertStringContainsString('aria-label="Remove the State filter"', $html);
    self::assertMatchesRegularExpression('/State.{0,200}Qualification/s', (string) preg_replace('/<[^>]+>/', ' ', $html));
  }

  /**
   * The pill and the option row cannot disagree about a value's name.
   *
   * Both are asserted against each other rather than against two typed
   * expectations: one resolver behind two surfaces is the property under test.
   * The seven values are one ticket's, so with `min_count: 1` every facet keeps
   * a non-empty result set and offers its row.
   */
  public function testEveryPillReadsWhatItsOptionRowReads(): void {
    $chosen = [
      'state' => 'working',
      'workflow' => 'bb_work',
      'priority' => '1',
      'assignee' => (string) $this->assignee->id(),
      'project' => (string) $this->project->id(),
      'group' => (string) $this->group->id(),
      'label' => (string) $this->label->id(),
    ];

    $query = [];
    foreach ($chosen as $identifier => $value) {
      $query[] = rawurlencode($identifier) . '[]=' . rawurlencode($value);
    }
    $html = $this->screenFor(implode('&', $query));
    $chips = $this->pillText($html);
    self::assertNotSame('', $chips, 'No filter pill rendered at all.');

    foreach ($chosen as $identifier => $value) {
      $row = $this->rowLabelIn($html, $identifier, $value);
      self::assertNotNull($row, sprintf('Facet %s offers no row for %s.', $identifier, $value));
      self::assertNotSame('', $row, sprintf('Facet %s renders an empty row label.', $identifier));
      self::assertStringContainsString(
        $row,
        $chips,
        sprintf('The %s pill does not read what its own option row reads.', $identifier),
      );
    }
  }

}
