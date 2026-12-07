<?php

declare(strict_types=1);

namespace Drupal\bb_core\Members;

use Symfony\Component\HttpFoundation\Response;

/**
 * Closes a Members dialog and has the members island re-render in place.
 *
 * No page load, so the list stays where it was. The island subscribes to
 * EVENT (`MembersIslandPlacementTrait`), and `island.events.js` refreshes it.
 * The dialog's status message rides along to the page's messages place
 * (`IslandMessagesSubscriber`); `island:focus` returns focus to the header
 * control the face names, since a row's own opener is replaced by the refresh.
 */
final class MembersDialogResponse {

  /**
   * The island event a finished Members dialog announces.
   */
  public const string EVENT = 'bakers.members.changed';

  /**
   * The empty answer that deletes the dialog and announces EVENT.
   *
   * @param string $focus
   *   The id of the element focus returns to.
   */
  public static function close(string $focus): Response {
    return new Response('', 200, [
      'Content-Type' => 'text/html; charset=UTF-8',
      'HX-Retarget' => 'closest [data-dialog]',
      'HX-Reswap' => 'delete',
      'HX-Trigger' => json_encode([self::EVENT => [], 'island:focus' => ['id' => $focus]], JSON_THROW_ON_ERROR),
    ]);
  }

}
