@tool @tool_speedup
Feature: Speed Up guided plan and reports
  In order to find and fix what slows down my site
  As an administrator
  I need a step-by-step plan, a Quick Check and detailed reports

  Scenario: A new site starts on the set-up step with clear instructions
    Given I log in as "admin"
    When I navigate to "Reports > Speed Up" in site administration
    Then I should see "Step 1 of 4"
    And I should see "Let's make sure Speed Up can see everything"
    And I should see "Cron processing the data"
    And I should see "How to fix"
    And I should see "Free forever, brought to you by"

  Scenario: An administrator can run Quick Check from the plan
    Given I log in as "admin"
    And I navigate to "Reports > Speed Up" in site administration
    And I click on "Quick Check" "link" in the ".tsu-stepper" "css_element"
    And I should see "Test your server in one minute"
    When I press "Run Quick Check"
    Then I should see "Database round trip"
    And I should see "Database commit"
    And I should see "Next: collect traffic"

  Scenario: An administrator can open every detailed report
    Given I log in as "admin"
    And I navigate to "Reports > Speed Up" in site administration
    And I click on "Fix" "link" in the ".tsu-stepper" "css_element"
    And I should see "Step 4 of 4"
    When I follow "All reports"
    And I click on "Plugins" "link" in the ".tsu-tabs" "css_element"
    Then I should see "How plugin time is measured"
    And I click on "Pages" "link" in the ".tsu-tabs" "css_element"
    And I should see "No requests recorded for this period yet."
    And I click on "Background tasks" "link" in the ".tsu-tabs" "css_element"
    And I should see "Ad hoc task queue"
    And I click on "Security" "link" in the ".tsu-tabs" "css_element"
    And I should see "Software security"
    And I click on "Findings" "link" in the ".tsu-tabs" "css_element"
    And I should see "No problems found."
    And I follow "Back to your plan"
    And I should see "Step 1 of 4"

  Scenario: The LMS Labs banner is off by default and can be turned on
    Given I log in as "admin"
    When I navigate to "Reports > Speed Up" in site administration
    Then I should not see "Explore 76 more Moodle plugins"
    And the following config values are set as admin:
      | showbanner | 1 | tool_speedup |
    And I navigate to "Reports > Speed Up" in site administration
    And I should see "Explore 76 more Moodle plugins"
