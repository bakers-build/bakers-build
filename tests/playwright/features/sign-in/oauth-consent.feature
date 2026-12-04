@feature:oauth-consent @cross-browser
Feature: OAuth consent for a self-registered client
  A client that registered itself at /oauth/register asks for access. The
  answer on the consent page leaves bakers.build as a whole page, so the
  client's redirect URI receives it, whatever its origin.

  Background:
    Given I am logged in as the account "north-lead"

  Scenario: Allow returns the code to a loopback client
    Given an OAuth client registered itself with a loopback redirect URI
    When I open the client's authorization request
    And I answer the consent with "Allow"
    Then the consent was submitted as a whole page
    And the browser arrives at the client's redirect URI with a code and the original state
    And the client exchanges the code for an access token

  Scenario: Allow with every scope the server advertises returns a code
    Given an OAuth client registered itself with a loopback redirect URI
    When I open the client's authorization request for every advertised scope
    And I answer the consent with "Allow"
    Then the browser arrives at the client's redirect URI with a code and the original state
    And the client exchanges the code for an access token

  Scenario: Deny returns access_denied to a loopback client
    Given an OAuth client registered itself with a loopback redirect URI
    When I open the client's authorization request
    And I answer the consent with "Deny"
    Then the consent was submitted as a whole page
    And the browser arrives at the client's redirect URI with the error "access_denied" and the original state

  Scenario Outline: Allow answers a whole-page redirect to a <kind> redirect URI
    Given an OAuth client registered itself with the redirect URI "<redirect_uri>"
    When I open the client's authorization request
    And I answer the consent with "Allow"
    Then the consent was submitted as a whole page
    And the consent redirects to the client's redirect URI with a code and the original state

    Examples:
      | kind          | redirect_uri                       |
      | https         | https://client.example.test/callback |
      | custom-scheme | bakers-e2e://callback              |
