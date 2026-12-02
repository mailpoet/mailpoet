<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoetTasks\Release;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;

class GitHubController {
  const PROJECT_MAILPOET = 'MAILPOET';
  const PROJECT_PREMIUM = 'PREMIUM';

  const FREE_ZIP_FILENAME = 'mailpoet.zip';
  const PREMIUM_ZIP_FILENAME = 'mailpoet-premium.zip';

  const RELEASE_SOURCE_BRANCH = 'release';

  // The gate job of .github/workflows/checks.yml; it fails when any job of that workflow
  // failed, including the integration and acceptance tests.
  const REQUIRED_CHECK_RUNS = ['All checks'];

  private const GITHUB_OWNER = 'mailpoet';
  private const API_BASE_URI = 'https://api.github.com/repos/' . self::GITHUB_OWNER;

  /** @var string */
  private $zipFilename;

  /** @var string */
  private $username;

  /** @var Client */
  private $httpClient;

  /** @var string */
  private $project;

  public function __construct(
    $username,
    $token,
    $project,
    ?Client $httpClient = null
  ) {
    $this->username = $username;
    $this->project = $project;
    $this->zipFilename = $project === self::PROJECT_MAILPOET ? self::FREE_ZIP_FILENAME : self::PREMIUM_ZIP_FILENAME;
    $this->httpClient = $httpClient ?? new Client([
      'auth' => [$username, $token],
      'headers' => [
        'Accept' => 'application/vnd.github.v3+json',
      ],
      'base_uri' => self::API_BASE_URI . "/{$this->getGithubPathByProject($project)}/",
    ]);
  }

  public function createReleasePullRequest($version) {
    $response = $this->httpClient->post('pulls', [
      'json' => [
        'title' => 'Release ' . $version,
        'head' => self::RELEASE_SOURCE_BRANCH,
        'base' => 'trunk',
      ],
    ]);
    $response = json_decode($response->getBody()->getContents(), true);
    $pullRequestNumber = $response['number'];
    if (!$pullRequestNumber) {
      throw new \Exception('Failed to create a new release pull request');
    }
    $this->assignPullRequest($pullRequestNumber);
  }

  private function assignPullRequest($pullRequestNumber) {
    // Assign the release PR to the person running the release (the authenticated user).
    // MailPoet no longer has a dedicated QA reviewer: the Porter runs the release and
    // smoke-tests the build, so no separate reviewer is requested here.
    $this->httpClient->post("issues/$pullRequestNumber/assignees", [
      'json' => ['assignees' => [$this->username]],
    ]);
  }

  public function checkReleasePullRequestPassed($version): string {
    $response = $this->httpClient->get('pulls', [
      'query' => [
        'state' => 'all',
        'head' => self::GITHUB_OWNER . ':' . self::RELEASE_SOURCE_BRANCH,
        'base' => 'trunk',
        'direction' => 'desc',
      ],
    ]);
    $response = json_decode($response->getBody()->getContents(), true);
    if (sizeof($response) === 0) {
      throw new \Exception('Failed to load release pull requests');
    }
    $githubProject = $this->getGithubPathByProject($this->project);
    $response = array_filter($response, function ($pullRequest) use ($version, $githubProject) {
      return $this->isFromProjectRepository($pullRequest, $githubProject)
        && strpos($pullRequest['title'], 'Release ' . $version) !== false;
    });
    if (sizeof($response) === 0) {
      throw new \Exception('Release pull request not found');
    }
    $releasePullRequest = reset($response);
    // Verify the CI builds passed. The release-PR approval requirement was removed when
    // MailPoet stopped using a dedicated QA reviewer; the Porter owns release verification.
    $this->checkPullRequestCheckRuns($releasePullRequest['head']['sha']);
    return $releasePullRequest['head']['sha'];
  }

  // A release pull request has more check runs than one page holds, so ask for each
  // required one by name.
  private function checkPullRequestCheckRuns(string $sha): void {
    $missing = [];
    $failed = [];
    foreach (self::REQUIRED_CHECK_RUNS as $name) {
      $response = $this->httpClient->get('commits/' . urlencode($sha) . '/check-runs', [
        'query' => ['check_name' => $name, 'per_page' => 100],
      ]);
      $response = json_decode($response->getBody()->getContents(), true);
      $checkRuns = $response['check_runs'] ?? [];
      if (empty($checkRuns)) {
        $missing[] = $name;
      }
      foreach ($checkRuns as $checkRun) {
        // A run that hasn't finished has no conclusion yet.
        if (!in_array($checkRun['conclusion'], ['success', 'skipped', 'neutral'], true)) {
          $failed[] = $checkRun['name'];
        }
      }
    }
    if (!empty($missing)) {
      throw new \Exception('Release pull request is missing GitHub Actions checks: ' . join(', ', $missing));
    }
    if (!empty($failed)) {
      throw new \Exception('Release pull request checks failed or are still running: ' . join(', ', $failed));
    }
  }

  public function publishRelease($version, $changelog, $releaseZipPath) {
    $this->ensureNoDraftReleaseExists();
    $this->ensureReleaseDoesNotExistYet($version);
    $releaseInfo = $this->createReleaseDraft($version, $changelog);

    // remove {?name,label} from the end of 'upload_url'
    $uploadUrl = preg_replace('/\{[^{}]+\}$/ui', '', $releaseInfo['upload_url']);
    $this->uploadReleaseZip($uploadUrl, $releaseZipPath);
    $this->publishDraftAsRelease($releaseInfo['id']);
  }

  public function getLatestCommitRevisionOnBranch($branch) {
    try {
      $response = $this->httpClient->get('commits/' . urlencode($branch));
      $data = json_decode($response->getBody()->getContents(), true);
    } catch (ClientException $e) {
      if ($e->getCode() === 404 || $e->getCode() === 422) {
        return null;
      }
      throw $e;
    }
    return $data['sha'];
  }

  public function projectBranchExists(string $project, string $branch): bool {
    $githubProject = $this->getGithubPathByProject($project);
    $branch = urlencode($branch);
    try {
      $this->httpClient->get(
        self::API_BASE_URI . "/{$githubProject}/git/ref/heads/{$branch}"
      );
    } catch (ClientException $e) {
      if ($e->getCode() === 404) {
        return false;
      }
      throw $e;
    }
    return true;
  }

  public function mergePullRequest(string $project, string $branch, ?string $expectedSha = null): void {
    $githubProject = $this->getGithubPathByProject($project);
    $pullRequest = $this->findPullRequest($githubProject, $branch);

    // Merge only the commit that was checked. Without one, merge the commit found just now.
    $sha = $expectedSha ?? $pullRequest['head']['sha'];
    if ($sha !== $pullRequest['head']['sha']) {
      throw new \Exception("Pull Request for branch '{$branch}' has new commits since it was checked");
    }

    // The sha makes GitHub refuse the merge when the branch changes after this point.
    $response = $this->httpClient->put(
      self::API_BASE_URI . "/{$githubProject}/pulls/{$pullRequest['number']}/merge",
      [
        'http_errors' => false,
        'json' => ['merge_method' => 'rebase', 'sha' => $sha],
      ]
    );

    if ($response->getStatusCode() !== 200) {
      $data = json_decode($response->getBody()->getContents(), true);
      throw new \Exception($data['message']);
    }
  }

  /**
   * Returns the only open pull request to trunk from the given branch of the project's own repository.
   * See doc for more: https://docs.github.com/en/rest/pulls/pulls#list-pull-requests
   * @param string $githubProject
   * @param string $branch
   * @return array
   */
  private function findPullRequest(string $githubProject, string $branch): array {
    $response = $this->httpClient->get(
      self::API_BASE_URI . "/{$githubProject}/pulls",
      [
        'query' => [
          'state' => 'open',
          'head' => self::GITHUB_OWNER . ':' . $branch,
          'base' => 'trunk',
        ],
      ]
    );
    $pullRequests = json_decode($response->getBody()->getContents(), true);
    $pullRequests = array_values(array_filter($pullRequests ?: [], function ($pullRequest) use ($githubProject) {
      return $this->isFromProjectRepository($pullRequest, $githubProject);
    }));

    if (count($pullRequests) === 0) {
      throw new \Exception('Pull Request not found');
    }
    if (count($pullRequests) > 1) {
      throw new \Exception("More than one open Pull Request found for branch: '{$branch}'");
    }
    return $pullRequests[0];
  }

  private function isFromProjectRepository(array $pullRequest, string $githubProject): bool {
    return ($pullRequest['head']['repo']['full_name'] ?? null) === self::GITHUB_OWNER . "/{$githubProject}";
  }

  private function ensureNoDraftReleaseExists() {
    $response = $this->httpClient->get('releases');
    $data = json_decode($response->getBody()->getContents(), true);
    if (is_array($data) && count($data) > 0 && $data[0]['draft']) {
      throw new \Exception('There are unpublished draft releases');
    }
  }

  private function ensureReleaseDoesNotExistYet($version) {
    try {
      $this->httpClient->get('releases/tags/' . urlencode($version));
      $existing = true;
    } catch (ClientException $e) {
      if ($e->getCode() !== 404) {
        throw $e;
      }
      $existing = false;
    }

    if ($existing) {
      throw new \Exception("Release with version '$version' already exists");
    }
  }

  private function createReleaseDraft($version, $changelog) {
    $response = $this->httpClient->post('releases', [
      'json' => [
        'draft' => true,
        'name' => $version,
        'tag_name' => $version,
        'target_commitish' => self::RELEASE_SOURCE_BRANCH,
        'body' => $changelog,
      ],
    ]);
    return json_decode($response->getBody()->getContents(), true);
  }

  private function uploadReleaseZip($uploadUrl, $releaseZipPath) {
    $this->httpClient->post($uploadUrl, [
      'headers' => [
        'Content-Type' => 'application/zip',
      ],
      'query' => [
        'name' => $this->zipFilename,
      ],
      'body' => fopen($releaseZipPath, 'rb'),
    ]);
  }

  private function publishDraftAsRelease($releaseId) {
    $this->httpClient->patch('releases/' . urlencode($releaseId), [
      'json' => [
        'draft' => false,
      ],
    ]);
  }

  private function getGithubPathByProject(string $project): string {
    $url = 'mailpoet-premium';
    if ($project === self::PROJECT_MAILPOET) {
      $url = 'mailpoet';
    }
    return urlencode($url);
  }

  /**
   * Gets the latest released version from GitHub
   * @return string|null The latest version number or null if no releases exist
   */
  public function getLastReleasedVersion(): ?string {
    $response = $this->httpClient->get('releases', [
      'query' => [
        'per_page' => 20,
      ],
    ]);
    $releases = json_decode($response->getBody()->getContents(), true);

    if (empty($releases)) {
      throw new \Exception('No released versions found');
    }

    $validReleases = array_filter($releases, function ($release) {
      return !$release['prerelease'] && VersionHelper::validateVersion($release['tag_name']);
    });
    if (empty($validReleases)) {
      throw new \Exception('No released versions matching MailPoet version format found');
    }

    // Get the first valid release (most recent) and return its tag name
    $latestRelease = reset($validReleases);
    return $latestRelease['tag_name'];
  }
}
