<?php declare(strict_types = 1);

namespace MailPoet\Test\Tasks\Release;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use MailPoetTasks\Release\GitHubController;
use Psr\Http\Message\RequestInterface;

class GitHubControllerTest extends \MailPoetUnitTest {
  public function testItPassesWhenAllChecksPassedAndIgnoresCommitStatuses() {
    // checks.yml runs for the push to release and for the pull request.
    $controller = $this->makeController([
      $this->checkRun('All checks', 'success'),
      $this->checkRun('All checks', 'success'),
      $this->checkRun('Notify Slack on failure', 'skipped'),
    ]);

    // The commit the checks passed for, so later checks look at the same one.
    verify($controller->checkReleasePullRequestPassed('5.1.0'))->equals('abc');
  }

  public function testItFailsWhenAllChecksFailed() {
    $controller = $this->makeController([
      $this->checkRun('All checks', 'success'),
      $this->checkRun('All checks', 'failure'),
    ]);

    $this->expectExceptionMessage('All checks');
    $controller->checkReleasePullRequestPassed('5.1.0');
  }

  public function testItFailsWhenAllChecksIsStillRunning() {
    $controller = $this->makeController([
      ['name' => 'All checks', 'status' => 'in_progress', 'conclusion' => null],
    ]);

    $this->expectExceptionMessage('All checks');
    $controller->checkReleasePullRequestPassed('5.1.0');
  }

  public function testItFailsWhenAllChecksDidNotRun() {
    $controller = $this->makeController([
      $this->checkRun('CodeQL', 'success'),
    ]);

    $this->expectExceptionMessage('missing GitHub Actions checks: All checks');
    $controller->checkReleasePullRequestPassed('5.1.0');
  }

  public function testItSeesAFailureAfterTheFirstHundredCheckRuns() {
    // A release pull request has more check runs than one page of the API returns.
    $checkRuns = array_fill(0, 150, $this->checkRun('Acceptance tests / Part 1', 'success'));
    $checkRuns[] = $this->checkRun('All checks', 'failure');
    $controller = $this->makeController($checkRuns);

    $this->expectExceptionMessage('checks failed or are still running: All checks');
    $controller->checkReleasePullRequestPassed('5.1.0');
  }

  public function testItIgnoresChecksOutsideTheChecksWorkflow() {
    $controller = $this->makeController([
      $this->checkRun('All checks', 'success'),
      $this->checkRun('WP.org Plugin Check', 'failure'),
    ]);

    $controller->checkReleasePullRequestPassed('5.1.0');
  }

  public function testItRequiresAllChecksForPremiumToo() {
    $controller = $this->makeController([
      $this->checkRun('All checks', 'failure'),
    ], GitHubController::PROJECT_PREMIUM);

    $this->expectExceptionMessage('checks failed or are still running: All checks');
    $controller->checkReleasePullRequestPassed('5.1.0');
  }

  public function testItFailsWhenAllChecksDidNotRunForPremium() {
    $controller = $this->makeController([
      $this->checkRun('CodeQL', 'success'),
    ], GitHubController::PROJECT_PREMIUM);

    $this->expectExceptionMessage('missing GitHub Actions checks: All checks');
    $controller->checkReleasePullRequestPassed('5.1.0');
  }

  public function testItFindsTheMatchingReleasePullRequest() {
    $controller = $this->makeController([
      $this->checkRun('All checks', 'success'),
    ], GitHubController::PROJECT_MAILPOET, [
      $this->pullRequest(1, 'someone/mailpoet', 'other'),
      $this->pullRequest(2, 'mailpoet/mailpoet', 'abc'),
    ]);

    verify($controller->checkReleasePullRequestPassed('5.1.0'))->equals('abc');
  }

  public function testItFailsWithoutAMatchingReleasePullRequest() {
    $controller = $this->makeController([
      $this->checkRun('All checks', 'success'),
    ], GitHubController::PROJECT_MAILPOET, [
      $this->pullRequest(1, 'someone/mailpoet', 'other'),
    ]);

    $this->expectExceptionMessage('Release pull request not found');
    $controller->checkReleasePullRequestPassed('5.1.0');
  }

  public function testItMergesTheMatchingPullRequest() {
    $merges = [];
    $controller = $this->makeMergeController([
      $this->pullRequest(1, 'someone/mailpoet', 'other'),
      $this->pullRequest(2, 'mailpoet/mailpoet', 'abc'),
    ], $merges);

    $controller->mergePullRequest(GitHubController::PROJECT_MAILPOET, 'release');

    verify($merges)->equals([[
      'path' => '/repos/mailpoet/mailpoet/pulls/2/merge',
      'body' => ['merge_method' => 'rebase', 'sha' => 'abc'],
    ]]);
  }

  public function testItMergesTheMatchingPremiumPullRequest() {
    $merges = [];
    $controller = $this->makeMergeController([
      $this->pullRequest(5, 'mailpoet/mailpoet-premium', 'def'),
    ], $merges, GitHubController::PROJECT_PREMIUM);

    $controller->mergePullRequest(GitHubController::PROJECT_PREMIUM, 'release');

    verify($merges)->equals([[
      'path' => '/repos/mailpoet/mailpoet-premium/pulls/5/merge',
      'body' => ['merge_method' => 'rebase', 'sha' => 'def'],
    ]]);
  }

  public function testItMergesTheExpectedCommit() {
    $merges = [];
    $controller = $this->makeMergeController([
      $this->pullRequest(2, 'mailpoet/mailpoet', 'abc'),
    ], $merges);

    $controller->mergePullRequest(GitHubController::PROJECT_MAILPOET, 'release', 'abc');

    verify($merges[0]['body']['sha'])->equals('abc');
  }

  public function testItDoesNotMergeWhenTheCommitIsNotTheExpectedOne() {
    $merges = [];
    $controller = $this->makeMergeController([
      $this->pullRequest(2, 'mailpoet/mailpoet', 'new'),
    ], $merges);

    $message = $this->mergeFailureMessage($controller, 'old');

    verify($message)->equals("Pull Request for branch 'release' has new commits since it was checked");
    verify($merges)->equals([]);
  }

  public function testItDoesNotMergeWithoutAMatchingPullRequest() {
    $merges = [];
    $controller = $this->makeMergeController([
      $this->pullRequest(1, 'someone/mailpoet', 'other'),
    ], $merges);

    $message = $this->mergeFailureMessage($controller);

    verify($message)->equals('Pull Request not found');
    verify($merges)->equals([]);
  }

  public function testItDoesNotMergeWhenSeveralPullRequestsMatch() {
    $merges = [];
    $controller = $this->makeMergeController([
      $this->pullRequest(1, 'mailpoet/mailpoet', 'abc'),
      $this->pullRequest(2, 'mailpoet/mailpoet', 'def'),
    ], $merges);

    $message = $this->mergeFailureMessage($controller);

    verify($message)->equals("More than one open Pull Request found for branch: 'release'");
    verify($merges)->equals([]);
  }

  private function mergeFailureMessage(GitHubController $controller, ?string $expectedSha = null): string {
    try {
      $controller->mergePullRequest(GitHubController::PROJECT_MAILPOET, 'release', $expectedSha);
    } catch (\Exception $e) {
      return $e->getMessage();
    }
    return '';
  }

  private function pullRequest(int $number, string $repository, string $sha): array {
    return [
      'number' => $number,
      'title' => 'Release 5.1.0',
      'head' => ['sha' => $sha, 'repo' => ['full_name' => $repository]],
    ];
  }

  /**
   * Lists the given pull requests and records the merge requests it receives.
   */
  private function makeMergeController(array $pullRequests, array &$merges, string $project = GitHubController::PROJECT_MAILPOET): GitHubController {
    $handler = function (RequestInterface $request) use ($pullRequests, &$merges): PromiseInterface {
      if ($request->getMethod() === 'PUT') {
        $merges[] = [
          'path' => $request->getUri()->getPath(),
          'body' => json_decode((string)$request->getBody(), true),
        ];
        return Create::promiseFor($this->jsonResponse(['merged' => true]));
      }
      return Create::promiseFor($this->jsonResponse($pullRequests));
    };
    $client = new Client(['handler' => HandlerStack::create($handler)]);
    return new GitHubController('mailpoet', 'token', $project, $client);
  }

  private function checkRun(string $name, string $conclusion): array {
    return ['name' => $name, 'status' => 'completed', 'conclusion' => $conclusion];
  }

  /**
   * Answers like GitHub: check runs filtered by check_name, at most 100 per page. The
   * release pull request's commit also has a failed CircleCI status, which no job posts
   * any more.
   */
  private function makeController(array $checkRuns, string $project = GitHubController::PROJECT_MAILPOET, ?array $pullRequests = null): GitHubController {
    $repository = $project === GitHubController::PROJECT_MAILPOET ? 'mailpoet/mailpoet' : 'mailpoet/mailpoet-premium';
    $pullRequests = $pullRequests ?? [$this->pullRequest(1, $repository, 'abc')];
    $handler = function (RequestInterface $request) use ($checkRuns, $pullRequests): PromiseInterface {
      $path = $request->getUri()->getPath();
      if (basename($path) === 'pulls') {
        return Create::promiseFor($this->jsonResponse($pullRequests));
      }
      if (strpos($path, '/statuses/') !== false) {
        return Create::promiseFor($this->jsonResponse([['context' => 'ci/circleci: build', 'state' => 'failure']]));
      }
      parse_str($request->getUri()->getQuery(), $query);
      if (isset($query['check_name'])) {
        $checkRuns = array_values(array_filter($checkRuns, function (array $checkRun) use ($query): bool {
          return $checkRun['name'] === $query['check_name'];
        }));
      }
      $page = array_slice($checkRuns, 0, min(100, (int)($query['per_page'] ?? 30)));
      return Create::promiseFor($this->jsonResponse(['total_count' => count($checkRuns), 'check_runs' => $page]));
    };
    $client = new Client(['handler' => HandlerStack::create($handler)]);
    return new GitHubController('mailpoet', 'token', $project, $client);
  }

  private function jsonResponse(array $data): Response {
    return new Response(200, [], (string)json_encode($data));
  }
}
