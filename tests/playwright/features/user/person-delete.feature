# The site administrator deletes a person on Drupal's own cancel page, because the
# people list has no shell to show a dialog in; what the person wrote stays with
# "Unknown user" as its author.
@feature:person-delete
Feature: Deleting a person

  Background:
    Given a person of the Northside workspace who wrote a ticket

  Scenario: The site administrator deletes a person and keeps their ticket
    Given I am logged in as "administrator"
    When I choose Delete for that person in the people list
    Then the page names the person, their workspace and that 1 ticket will show "Unknown user"
    When I confirm deleting that person
    Then a toast confirms that the person was deleted
    And that person's delete page no longer exists
    And the person's ticket shows "Unknown user" as its author

  Scenario: The owner of a workspace cannot be deleted
    Given that person owns a workspace
    And I am logged in as "administrator"
    When I choose Delete for that person in the people list
    Then the page names that workspace as the reason and offers no Delete

  Scenario: A workspace administrator cannot delete a person
    Given I am logged in as the account "north-lead"
    When I open the delete page of that person
    Then deleting that person is denied
