@functional
Feature: Sign-in behind a protecting proxy
  A proxy that checks HTTP Basic auth, such as a protected frp preview, forwards
  its own Authorization header to the site. Cookie-only pages ignore those
  credentials, so the login page loads and sign-in completes without a loop.

  Background:
    Given a protecting proxy forwards Basic credentials that match no account

  Scenario: The login page answers directly
    Then "/user/login" answers 200 without a redirect

  Scenario: An anonymous workspace page redirects to sign-in once
    Then "/bakers/tickets" redirects once to sign-in

  Scenario: A one-time login lands on its destination
    When I follow a one-time login for "north-lead" to "/bakers/tickets"
    Then the address is "/bakers/tickets"
    And I am logged in
