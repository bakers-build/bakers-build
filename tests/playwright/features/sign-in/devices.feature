@feature:devices
Feature: Signing out a confirmed device
  A device stays signed in until its person ends it. Everyone sees and signs
  out their own devices only.

  Scenario: A person signs out a device they confirmed
    Given I am logged in as the account "fixture-settings"
    And a device code was requested by the CLI on machine "e2e-lost-laptop"
    When I open the device verification page for that code
    And I confirm the device sign-in
    Then the device is signed in
    When I follow the result's "See or sign out your devices" action
    Then the device "e2e-lost-laptop" is listed
    When I sign out the device "e2e-lost-laptop"
    Then a toast confirms "Device signed out."
    And the device "e2e-lost-laptop" is not listed
    And the device's next request is refused

  Scenario: Another account is denied
    Given I am logged in as the account "north-contributor"
    When I open the devices page of "north-lead"
    Then the devices page is denied

  Scenario: A signed-out visitor is sent to the login
    When I open the devices page of "north-lead"
    Then the address is "/user/login"
