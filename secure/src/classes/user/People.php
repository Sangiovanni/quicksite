<?php
/**
 * The engine's caller of the user interface: it finds the implementation,
 * checks it, calls it, and checks every answer against the contract.
 */

declare(strict_types=1);

namespace QuickSite;

use Closure;
use LogicException;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Calls the user interface: finds the implementation, the deployer's or the example's, checks it, and checks each answer against the contract before the engine reads it. It is the only code that talks to an implementation.
 *
 * It finds the implementation in the two folders it is given: the deployer's
 * own, <secure>/user/, and the example's, <secure>/user-examples/. The
 * deployer's entry runs whenever it is there, and nothing of the example
 * then; a deployer's folder that can't be read is never taken for one
 * without an entry. The implementation is loaded and checked once, when
 * first needed, and kept; one that can't be used throws the same fault each
 * time it is asked for.
 *
 * An answer is checked whole before it is returned: every value JSON's, the
 * shape its method's schema says, every number an integer, then what a
 * schema can't say. A wrong one throws a UserContractException that names
 * the method and each error's pointer and code, never a value: a pointer
 * names only the members the contract names, and points to the value that
 * holds any other.
 *
 * Whatever an implementation prints, and every header or status it sets
 * while it is called, is dropped: the cookies a checked answer asks for are
 * the only thing an implementation sends with the request's answer, and
 * the engine alone writes them (cookieLine()).
 *
 * operation()'s answer and membership()'s are checked only in their general
 * shape: the engine hands them on and reads none of them but the status and the
 * wait, so a wrong one breaks the request it answers, every other answering.
 */
final class People
{
    /** The version of the contract this engine keeps: an implementation's contract() must answer it. */
    public const CONTRACT = 2;

    /** The name of an implementation's entry, in its folder. */
    public const ENTRY = 'implementation.php';

    /** A command's name, and an operation's: letters and digits, starting with a letter, as a command's file is named. */
    public const COMMAND_NAME = '^[A-Za-z][A-Za-z0-9]*\z';

    /** A category's name: lowercase words of letters, digits and underscores, each starting with a letter, joined by dots. */
    public const CATEGORY_NAME = '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)*\z';

    /** A project's id, as the address carries it: letters, digits and hyphens. */
    public const PROJECT_ID = '^[A-Za-z0-9-]+\z';

    /** An answer's code: <area>.<what>, two words in lowercase snake case joined by a dot. */
    public const ANSWER_CODE = '^[a-z][a-z0-9]*(_[a-z0-9]+)*\.[a-z][a-z0-9]*(_[a-z0-9]+)*\z';

    /** The scopes a command has: global, or a project's. */
    private const SCOPES = ['global', 'project'];

    /** The interfaces every implementation implements; UserAccounts, UserStars, UserPreferences, UserMemberships, UserStorage and UserAgentAccess are optional. */
    private const REQUIRED = [UserCapabilities::class, UserRecognition::class, UserAccess::class];

    /** The most errors the message of a wrong answer names; the exception holds them all. */
    private const NAMED = 10;

    /** The prefixes of a cookie's name that a browser takes only over HTTPS, compared without regard to case. */
    private const HTTPS_PREFIXES = ['__host-', '__secure-'];

    /** The schema of the answer of each method of the three required interfaces, of UserStars, of UserPreferences, of UserStorage and of UserAgentAccess, by the method's name. */
    private const ANSWERS = [
        'offers' => UserCapabilities::OFFERS,
        'identify' => UserRecognition::IDENTIFY,
        'describe' => UserRecognition::DESCRIBE,
        'allowed' => UserAccess::ALLOWED,
        'projects' => UserAccess::PROJECTS,
        'stars' => UserStars::STARS,
        'preferences' => UserPreferences::PREFERENCES,
        'storage' => UserStorage::STORAGE,
        'mayGrow' => UserStorage::GROWTH,
        'agentAllowed' => UserAccess::ALLOWED,
        'agentProjects' => UserAgentAccess::AGENT_PROJECTS,
    ];

    /** The implementation, once loaded and checked. */
    private ?object $implementation = null;

    /** Why the implementation can't be used, once found: thrown again each time it is asked for. */
    private ?UserContractException $broken = null;

    /** @var WeakMap<UserRequest, array<string, mixed>> offers()'s checked answer to each request asked: the implementation is asked once per request */
    private readonly WeakMap $offered;

    /** @var WeakMap<UserRequest, list<array{name: string, value: string, max_age: int}>> the cookies each request's checked answers asked for, in the order they came: the engine sends them with the request's answer */
    private readonly WeakMap $cookies;

    /**
     * @param string $deployerFolder the folder of the deployer's own implementation, <secure>/user
     * @param string $examplesFolder the folder of the example, <secure>/user-examples
     */
    public function __construct(private readonly string $deployerFolder, private readonly string $examplesFolder)
    {
        $this->offered = new WeakMap();
        $this->cookies = new WeakMap();
    }

    /**
     * Loads the implementation if it isn't yet, and checks it: an entry that loads and returns an object, which implements the three required interfaces and keeps this engine's version of the contract.
     *
     * @throws UserContractException when it can't be used
     */
    public function check(): void
    {
        $this->implementation();
    }

    /**
     * Returns the entry the engine runs: the deployer's when it is there, whatever it is, otherwise the example's.
     *
     * @throws UserContractException when whether the deployer's entry is there can't be told: their folder, or the folder that holds it, can't be searched, or their folder is no folder
     */
    public function entry(): string
    {
        $entry = $this->deployerFolder . '/' . self::ENTRY;
        // An entry is surely absent only from a folder that can be searched,
        // or when its folder is itself surely missing: anything else can't be
        // told, and is never taken for an absence.
        try {
            $present = self::present($entry);
        } catch (RuntimeException) {
            throw new UserContractException('The user interface\'s folder ' . $this->deployerFolder . ' can\'t be read: whether it holds ' . self::ENTRY . ' can\'t be told.');
        }
        return $present ? $entry : $this->examplesFolder . '/' . self::ENTRY;
    }

    /**
     * Returns what the implementation offers this request, once checked: asked once per request, the same answer each time after.
     *
     * An operation listed, or first_run true, is a wrong answer from an
     * implementation that doesn't implement UserAccounts; so is an address
     * to sign in elsewhere while signIn is listed: the address is where a
     * person is sent when signing in isn't offered.
     *
     * @return array{operations: list<string>, first_run: bool, sign_in_elsewhere: string|null, login_chosen: bool, account_elsewhere: string|null}
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     */
    public function offers(#[\SensitiveParameter] UserRequest $request): array
    {
        if (isset($this->offered[$request])) {
            return $this->offered[$request];
        }
        $implementation = $this->implementation();
        $answer = self::ask('offers', static fn (): array => $implementation->offers($request));
        $errors = self::shapeErrors('offers', self::ANSWERS['offers'], $answer);
        if ($errors === [] && !$implementation instanceof UserAccounts) {
            foreach (array_keys($answer['operations']) as $index) {
                $errors[] = self::error('/operations/' . $index, 'contract.not_implemented');
            }
            if ($answer['first_run']) {
                $errors[] = self::error('/first_run', 'contract.not_implemented');
            }
        }
        if ($errors === [] && $answer['sign_in_elsewhere'] !== null && in_array('signIn', $answer['operations'], true)) {
            $errors[] = self::error('/sign_in_elsewhere', 'contract.sign_in_offered');
        }
        self::refuse('offers', $errors);
        return $this->offered[$request] = $answer;
    }

    /**
     * Returns who is calling, once checked, and keeps its cookies for the request's answer.
     *
     * The token is the implementation's: someone recognized comes with one or
     * without. A token with nobody is a wrong answer; so are a figure in
     * ends_in with nobody, the seconds left going with someone recognized only,
     * a cookie named twice and a cookie a browser would drop (cookieErrors()),
     * and an agent where none can be (agentErrors()).
     *
     * The answer returned always says agent, null where the implementation left
     * it out: whoever reads it is never left to tell the two apart.
     *
     * @return array{user_id: string|null, cookies: list<array{name: string, value: string, max_age: int}>, ends_in: int|null, token: string|null, agent: array{id: string, name: string, budget: int|null}|null}
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     */
    public function identify(#[\SensitiveParameter] UserRequest $request): array
    {
        $implementation = $this->implementation();
        $answer = self::ask('identify', static fn (): array => $implementation->identify($request));
        $errors = self::shapeErrors('identify', self::ANSWERS['identify'], $answer);
        if ($errors === []) {
            if ($answer['user_id'] === null && $answer['token'] !== null) {
                $errors[] = self::error('/token', 'contract.token_without_user');
            }
            if ($answer['user_id'] === null && $answer['ends_in'] !== null) {
                $errors[] = self::error('/ends_in', 'contract.ends_in_without_user');
            }
            $answer += ['agent' => null];
            $errors = [...$errors, ...self::cookieErrors($answer['cookies'], $request->https), ...self::agentErrors($answer, $request, $implementation instanceof UserAgentAccess)];
        }
        self::refuse('identify', $errors);
        $this->keepCookies($request, $answer['cookies']);
        return $answer;
    }

    /**
     * Returns the cookies the implementation's answers asked for during a request, once checked, in the order they came: identify()'s, then operation()'s.
     *
     * The engine sends them with the request's answer, each as its own
     * Set-Cookie line; an answer to a fault of the implementation carries none.
     *
     * @return list<array{name: string, value: string, max_age: int}>
     */
    public function cookies(#[\SensitiveParameter] UserRequest $request): array
    {
        return $this->cookies[$request] ?? [];
    }

    /**
     * Returns the value of the Set-Cookie line that sets a cookie the user interface asked for: its name and value, its Max-Age, Path=/, HttpOnly, SameSite=Lax, and Secure when the request came over HTTPS.
     *
     * Every cookie the engine sends for an implementation is for the whole
     * host, never readable by a page's scripts, and never sent by a request
     * another site starts but a navigation; over HTTPS, it is never sent over
     * plain HTTP. No Domain: the host that set it alone gets it back. A
     * Max-Age of 0 clears it. An implementation chooses none of them.
     *
     * @param array{name: string, value: string, max_age: int} $cookie a cookie of a checked answer
     */
    public static function cookieLine(#[\SensitiveParameter] array $cookie, bool $https): string
    {
        return $cookie['name'] . '=' . $cookie['value'] . '; Max-Age=' . $cookie['max_age'] . '; Path=/; HttpOnly; SameSite=Lax' . ($https ? '; Secure' : '');
    }

    /**
     * Returns the display names of the people asked about whom the implementation knows, once checked: an id it wasn't asked about is a wrong answer, and so is an id named twice.
     *
     * @param list<string> $userIds
     * @return list<array{user_id: string, display_name: string}>
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     * @throws LogicException when the ids are not a list of user ids, each once
     */
    public function describe(array $userIds): array
    {
        self::expect(
            array_is_list($userIds) && array_filter($userIds, static fn (mixed $id): bool => !self::isUserId($id)) === [] && count(array_unique($userIds)) === count($userIds),
            'describe() is asked about a list of user ids, each once'
        );
        $implementation = $this->implementation();
        $answer = self::ask('describe', static fn (): array => $implementation->describe($userIds));
        $errors = self::shapeErrors('describe', self::ANSWERS['describe'], $answer);
        if ($errors === []) {
            $asked = array_fill_keys($userIds, true);
            $seen = [];
            foreach ($answer as $index => $person) {
                if (!isset($asked[$person['user_id']])) {
                    $errors[] = self::error('/' . $index . '/user_id', 'contract.not_asked');
                } elseif (isset($seen[$person['user_id']])) {
                    $errors[] = self::error('/' . $index . '/user_id', 'contract.duplicate');
                }
                $seen[$person['user_id']] = true;
            }
        }
        self::refuse('describe', $errors);
        return $answer;
    }

    /**
     * Returns which of the commands given a person may run, in a project or globally with null, once checked: their names, each once, in the order given; a name it wasn't asked about is a wrong answer. With no command, the implementation isn't asked.
     *
     * The question never mixes scopes: with a project, only project commands;
     * with none, only global ones. The implementation is handed each
     * command's name and its category's, and no scope, so this is what keeps
     * whatever covers a project's commands from ever reaching a global one.
     * Only a command that needs a grant is asked about.
     *
     * @param list<array{name: string, category: string, scope: string, grant: bool}> $commands each command with its category's name, its scope (global or project) and whether it needs a grant, as the engine's own list of commands says
     * @return list<string>
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     * @throws LogicException when the user id or the project's id is not one, or the commands are not a list of commands that need a grant, of the question's scope, each once
     */
    public function allowed(string $userId, ?string $project, array $commands): array
    {
        self::expect(self::isUserId($userId), 'allowed() is asked about a user id');
        $asked = self::askedAbout('allowed', $project, $commands, false);
        if ($asked === []) {
            return [];
        }
        $implementation = $this->implementation();
        return self::namedAmong('allowed', $asked, self::ask('allowed', static fn (): array => $implementation->allowed($userId, $project, $asked)));
    }

    /**
     * Tells whether the implementation knows the agents that call for a person: whether it implements UserAgentAccess.
     *
     * @throws UserContractException when the implementation can't be used
     */
    public function keepsAgentAccess(): bool
    {
        return $this->implementation() instanceof UserAgentAccess;
    }

    /**
     * Returns which of the commands given an agent may run for its person, in a project or globally with null, once checked as allowed()'s answer is: their names, each once, in the order given; a name it wasn't asked about is a wrong answer. With no command, the implementation isn't asked.
     *
     * The question is allowed()'s, but that a command that needs no grant may
     * be in it: one open to anybody signed in is an agent's only when this names
     * it.
     *
     * @param list<array{name: string, category: string, scope: string, grant: bool}> $commands as allowed() takes them, those that need no grant with them
     * @return list<string>
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     * @throws LogicException when the implementation keeps no agents' access, the user id, the agent's id or the project's id is not one, or the commands are not a list of commands of the question's scope, each once
     */
    public function agentAllowed(string $userId, string $agent, ?string $project, array $commands): array
    {
        $implementation = $this->agentAccess('agentAllowed', $userId, $agent);
        $asked = self::askedAbout('agentAllowed', $project, $commands, true);
        if ($asked === []) {
            return [];
        }
        return self::namedAmong('agentAllowed', $asked, self::ask('agentAllowed', static fn (): array => $implementation->agentAllowed($userId, $agent, $project, $asked)));
    }

    /**
     * Returns the ids of the projects an agent is limited to, once checked: each once, sorted. One that isn't its person's is no wrong answer: whoever reads this cuts projects() by it, or asks allowed() too.
     *
     * @return list<string>
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     * @throws LogicException when the implementation keeps no agents' access, or the user id or the agent's id is not one
     */
    public function agentProjects(string $userId, string $agent): array
    {
        $implementation = $this->agentAccess('agentProjects', $userId, $agent);
        $answer = self::ask('agentProjects', static fn (): array => $implementation->agentProjects($userId, $agent));
        self::refuse('agentProjects', self::shapeErrors('agentProjects', self::ANSWERS['agentProjects'], $answer));
        $ids = array_values(array_unique($answer));
        sort($ids, SORT_STRING);
        return $ids;
    }

    /**
     * Has the implementation end an agent, at its own request: the one that came with the request, by the two ids identify() answered for it.
     *
     * @throws UserContractException when the implementation can't be used, or it throws
     * @throws LogicException when the implementation keeps no agents' access, or the user id or the agent's id is not one
     */
    public function disconnectAgent(string $userId, string $agent): void
    {
        $implementation = $this->agentAccess('disconnectAgent', $userId, $agent);
        self::ask('disconnectAgent', static fn () => $implementation->disconnectAgent($userId, $agent));
    }

    /**
     * Returns the implementation for a question about an agent, the two ids checked and the part kept.
     *
     * @throws UserContractException when the implementation can't be used
     * @throws LogicException when it keeps no agents' access, or the user id or the agent's id is not one
     */
    private function agentAccess(string $method, string $userId, string $agent): UserAgentAccess
    {
        self::expect(self::isUserId($userId), $method . '() is asked about a user id');
        self::expect(self::isAgentId($agent), $method . '() is asked about an agent\'s id');
        $implementation = $this->implementation();
        self::expect($implementation instanceof UserAgentAccess, $method . '() is asked only of an implementation that keeps agents\' access');
        return $implementation;
    }

    /**
     * Returns the commands of a question, each name with its category's, as the implementation is handed them; none for no command.
     *
     * @param array<array-key, mixed> $commands
     * @param bool $open whether a command that needs no grant may be asked about
     * @return array<string, string>
     * @throws LogicException when the project's id is not one, or the commands are not a list of commands of the question's scope, each once, or one that needs no grant is among them and may not be
     */
    private static function askedAbout(string $method, ?string $project, array $commands, bool $open): array
    {
        self::expect($project === null || self::isProject($project), $method . '() is asked about a project\'s id, or none');
        self::expect(array_is_list($commands), $method . '() is asked about a list of commands');
        $scope = $project === null ? 'global' : 'project';
        $asked = [];
        foreach ($commands as $command) {
            self::expect(
                is_array($command) && self::matches(self::COMMAND_NAME, $command['name'] ?? null) && self::matches(self::CATEGORY_NAME, $command['category'] ?? null)
                    && in_array($command['scope'] ?? null, self::SCOPES, true) && is_bool($command['grant'] ?? null),
                $method . '() is asked about a list of commands, each with its name, its category, its scope and whether it needs a grant'
            );
            self::expect($command['grant'] || $open, $method . '() is asked only about commands that need a grant');
            self::expect($command['scope'] === $scope, $method . '() never mixes scopes: with a project, only project commands; with none, only global ones');
            self::expect(!isset($asked[$command['name']]), $method . '() is asked about each command once');
            $asked[$command['name']] = $command['category'];
        }
        return $asked;
    }

    /**
     * Returns the names an answer gives among those asked about, once checked: each once, in the order they were asked.
     *
     * @param array<string, string> $asked what askedAbout() returned
     * @param array<array-key, mixed> $answer
     * @return list<string>
     * @throws UserContractException when the answer is wrong, a name it wasn't asked about included
     */
    private static function namedAmong(string $method, array $asked, array $answer): array
    {
        $errors = self::shapeErrors($method, self::ANSWERS[$method], $answer);
        if ($errors === []) {
            foreach ($answer as $index => $name) {
                if (!isset($asked[$name])) {
                    $errors[] = self::error('/' . $index, 'contract.not_asked');
                }
            }
        }
        self::refuse($method, $errors);
        return array_values(array_intersect(array_keys($asked), $answer));
    }

    /**
     * Tells the implementation that a project was created by a person, who becomes its data.
     *
     * @throws UserContractException when the implementation can't be used, or it throws
     * @throws LogicException when the project's id or the user id is not one
     */
    public function projectCreated(string $project, string $userId): void
    {
        self::expect(self::isProject($project), 'projectCreated() is told of a project\'s id');
        self::expect(self::isUserId($userId), 'projectCreated() is told of a user id');
        $implementation = $this->implementation();
        self::ask('projectCreated', static fn () => $implementation->projectCreated($project, $userId));
    }

    /**
     * Tells the implementation that a project is gone, so that it forgets what it holds about it; who may delete a project is allowed()'s answer, asked before.
     *
     * @throws UserContractException when the implementation can't be used, or it throws
     * @throws LogicException when the project's id is not one
     */
    public function projectDeleted(string $project): void
    {
        self::expect(self::isProject($project), 'projectDeleted() is told of a project\'s id');
        $implementation = $this->implementation();
        self::ask('projectDeleted', static fn () => $implementation->projectDeleted($project));
    }

    /**
     * Returns the ids of every project a person belongs to, once checked: each once, sorted, unpaged; with the project they selected, only when it is among them, otherwise null.
     *
     * A project's name is the engine's, which the implementation doesn't
     * know, so only the engine can sort by it and cut a page. A selected
     * project not among the list is no wrong answer: a project deleted or
     * left makes it so. It is dropped here, so that no reader meets it.
     *
     * @return array{projects: list<string>, selected: string|null}
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     * @throws LogicException when the user id is not one
     */
    public function projects(string $userId): array
    {
        self::expect(self::isUserId($userId), 'projects() is asked about a user id');
        $implementation = $this->implementation();
        $answer = self::ask('projects', static fn (): array => $implementation->projects($userId));
        self::refuse('projects', self::shapeErrors('projects', self::ANSWERS['projects'], $answer));
        $ids = array_values(array_unique($answer['projects']));
        sort($ids, SORT_STRING);
        return ['projects' => $ids, 'selected' => in_array($answer['selected'], $ids, true) ? $answer['selected'] : null];
    }

    /**
     * Has the implementation save the project a person selects, which the engine's caller has found among their projects().
     *
     * @throws UserContractException when the implementation can't be used, or it throws
     * @throws LogicException when the user id or the project's id is not one
     */
    public function selectProject(string $userId, string $project): void
    {
        self::expect(self::isUserId($userId), 'selectProject() is asked about a user id');
        self::expect(self::isProject($project), 'selectProject() is handed a project\'s id');
        $implementation = $this->implementation();
        self::ask('selectProject', static fn () => $implementation->selectProject($userId, $project));
    }

    /**
     * Tells whether the implementation keeps a person's stars: whether it implements UserStars.
     *
     * @throws UserContractException when the implementation can't be used
     */
    public function keepsStars(): bool
    {
        return $this->implementation() instanceof UserStars;
    }

    /**
     * Returns the projects a person starred among the projects given, once checked: each once, in the order given; null when the implementation keeps no stars, which is no wrong answer.
     *
     * The projects given are the person's, as projects() answered them: a
     * star on any other project, deleted or left, is no wrong answer, and is
     * dropped here, as an id named twice is, so that no reader meets it.
     *
     * @param list<string> $projects the person's projects, as projects() answered them
     * @return list<string>|null
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     * @throws LogicException when the user id is not one, or the projects are not a list of projects' ids
     */
    public function stars(string $userId, array $projects): ?array
    {
        self::expect(self::isUserId($userId), 'stars() is asked about a user id');
        self::expect(array_is_list($projects) && array_filter($projects, static fn (mixed $id): bool => !self::isProject($id)) === [], 'stars() is answered among a list of projects\' ids');
        $implementation = $this->implementation();
        if (!$implementation instanceof UserStars) {
            return null;
        }
        $answer = self::ask('stars', static fn (): array => $implementation->stars($userId));
        self::refuse('stars', self::shapeErrors('stars', self::ANSWERS['stars'], $answer));
        return array_values(array_unique(array_intersect($projects, $answer)));
    }

    /**
     * Has the implementation star a project for a person, or unstar it, the project being one the engine's caller has found among their projects().
     *
     * @throws UserContractException when the implementation can't be used, or it throws
     * @throws LogicException when the implementation keeps no stars, or the user id or the project's id is not one
     */
    public function starProject(string $userId, string $project, bool $starred): void
    {
        self::expect(self::isUserId($userId), 'starProject() is asked about a user id');
        self::expect(self::isProject($project), 'starProject() is handed a project\'s id');
        $implementation = $this->implementation();
        self::expect($implementation instanceof UserStars, 'starProject() is asked only of an implementation that keeps stars');
        self::ask('starProject', static fn () => $implementation->starProject($userId, $project, $starred));
    }

    /**
     * Tells whether the implementation keeps a person's preferences: whether it implements UserPreferences.
     *
     * @throws UserContractException when the implementation can't be used
     */
    public function keepsPreferences(): bool
    {
        return $this->implementation() instanceof UserPreferences;
    }

    /**
     * Returns what a person chose among the preferences the engine declares, once checked: each name they chose with its value, in the order the answer gave them; null when the implementation keeps no preferences, which is no wrong answer.
     *
     * A name the engine does not declare, and a value its name does not take,
     * are no wrong answer, and are dropped here, so that no reader meets them:
     * that preference reads as not chosen. A name named twice is a wrong
     * answer.
     *
     * @param array<string, list<string>> $declared each name the engine declares, with the values it takes
     * @return list<array{name: string, value: string}>|null
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     * @throws LogicException when the user id is not one, or a name declared or a value it takes has not the shape of one
     */
    public function preferences(string $userId, array $declared): ?array
    {
        self::expect(self::isUserId($userId), 'preferences() is asked about a user id');
        foreach ($declared as $name => $values) {
            self::expect(
                self::isPreferenceName($name) && is_array($values) && array_is_list($values)
                    && array_filter($values, static fn (mixed $value): bool => !self::isPreferenceValue($value)) === [],
                'preferences() is answered among the names the engine declares, each with a list of the values it takes'
            );
        }
        $implementation = $this->implementation();
        if (!$implementation instanceof UserPreferences) {
            return null;
        }
        $answer = self::ask('preferences', static fn (): array => $implementation->preferences($userId));
        $errors = self::shapeErrors('preferences', self::ANSWERS['preferences'], $answer);
        if ($errors === []) {
            $seen = [];
            foreach ($answer as $index => $preference) {
                if (isset($seen[$preference['name']])) {
                    $errors[] = self::error('/' . $index . '/name', 'contract.duplicate');
                }
                $seen[$preference['name']] = true;
            }
        }
        self::refuse('preferences', $errors);
        return array_values(array_filter(
            $answer,
            static fn (array $preference): bool => in_array($preference['value'], $declared[$preference['name']] ?? [], true)
        ));
    }

    /**
     * Has the implementation keep one value under a name for a person, the name one the engine declares and the value one that name takes, as the engine's caller has found them.
     *
     * @throws UserContractException when the implementation can't be used, or it throws
     * @throws LogicException when the implementation keeps no preferences, or the user id, the name or the value has not the shape of one
     */
    public function setPreference(string $userId, string $name, string $value): void
    {
        self::expect(self::isUserId($userId), 'setPreference() is asked about a user id');
        self::expect(self::isPreferenceName($name) && self::isPreferenceValue($value), 'setPreference() is handed a name and a value of a preference\'s shape');
        $implementation = $this->implementation();
        self::expect($implementation instanceof UserPreferences, 'setPreference() is asked only of an implementation that keeps preferences');
        self::ask('setPreference', static fn () => $implementation->setPreference($userId, $name, $value));
    }

    /**
     * Tells whether the implementation keeps a person's storage: whether it implements UserStorage.
     *
     * @throws UserContractException when the implementation can't be used
     */
    public function keepsStorage(): bool
    {
        return $this->implementation() instanceof UserStorage;
    }

    /**
     * Returns a person's storage figure and the projects charged to them, once checked: each project once, sorted; null when the implementation keeps no storage, which is no wrong answer.
     *
     * Beyond its schema, UserStorage::STORAGE: a figure whose used is empty,
     * this installation's own entry being always there.
     *
     * @return array{total: int|null, used: non-empty-list<array{label: string, amount: int}>, charged: list<string>}|null
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     * @throws LogicException when the user id is not one
     */
    public function storage(string $userId): ?array
    {
        self::expect(self::isUserId($userId), 'storage() is asked about a user id');
        $implementation = $this->implementation();
        if (!$implementation instanceof UserStorage) {
            return null;
        }
        $answer = self::ask('storage', static fn (): array => $implementation->storage($userId));
        self::refuse('storage', self::shapeErrors('storage', self::ANSWERS['storage'], $answer) ?: self::figureErrors($answer, ''));
        $charged = array_values(array_unique($answer['charged']));
        sort($charged, SORT_STRING);
        return ['total' => $answer['total'], 'used' => $answer['used'], 'charged' => $charged];
    }

    /**
     * Returns whether a write may add bytes to a project, or with null to what the caller holds outside any or is about to make, once checked; null when the implementation keeps no storage: there is no limit then.
     *
     * Beyond its schema, UserStorage::GROWTH: a figure whose used is empty.
     *
     * @return array{allowed: bool, figure: array{total: int|null, used: non-empty-list<array{label: string, amount: int}>}|null}|null
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     * @throws LogicException when the user id or the project's id is not one, or the bytes are under 0
     */
    public function mayGrow(string $userId, ?string $project, int $bytes): ?array
    {
        self::expect(self::isUserId($userId), 'mayGrow() is asked for a user id');
        self::expect($project === null || self::isProject($project), 'mayGrow() is handed a project\'s id, or none');
        self::expect($bytes >= 0, 'mayGrow() is handed a number of bytes from 0');
        $implementation = $this->implementation();
        if (!$implementation instanceof UserStorage) {
            return null;
        }
        $answer = self::ask('mayGrow', static fn (): array => $implementation->mayGrow($userId, $project, $bytes));
        $errors = self::shapeErrors('mayGrow', self::ANSWERS['mayGrow'], $answer);
        self::refuse('mayGrow', $errors ?: ($answer['figure'] === null ? [] : self::figureErrors($answer['figure'], '/figure')));
        return $answer;
    }

    /**
     * Tells the implementation what a project holds now.
     *
     * @throws UserContractException when the implementation can't be used, or it throws
     * @throws LogicException when the implementation keeps no storage, the project's id is not one, or the bytes are under 0
     */
    public function projectHolds(string $project, int $bytes): void
    {
        self::expect(self::isProject($project) && $bytes >= 0, 'projectHolds() is handed a project\'s id and a number of bytes from 0');
        $implementation = $this->implementation();
        self::expect($implementation instanceof UserStorage, 'projectHolds() is told only to an implementation that keeps storage');
        self::ask('projectHolds', static fn () => $implementation->projectHolds($project, $bytes));
    }

    /**
     * Tells the implementation what a person holds outside any project.
     *
     * @throws UserContractException when the implementation can't be used, or it throws
     * @throws LogicException when the implementation keeps no storage, the user id is not one, or the bytes are under 0
     */
    public function personHolds(string $userId, int $bytes): void
    {
        self::expect(self::isUserId($userId) && $bytes >= 0, 'personHolds() is handed a user id and a number of bytes from 0');
        $implementation = $this->implementation();
        self::expect($implementation instanceof UserStorage, 'personHolds() is told only to an implementation that keeps storage');
        self::ask('personHolds', static fn () => $implementation->personHolds($userId, $bytes));
    }

    /**
     * Returns the errors of a figure whose shape is checked: a used with no entry, which holds this installation's own first.
     *
     * @param array{used: list<array{label: string, amount: int}>} $figure
     * @return list<array{field: string, code: string}>
     */
    private static function figureErrors(array $figure, string $field): array
    {
        return $figure['used'] === [] ? [self::error($field . '/used', 'contract.no_own_entry')] : [];
    }

    /**
     * Hands an operation at the account door to the implementation, and returns its answer once checked in its general shape, keeping its cookies for the request's answer; null when the implementation has no operation at all, which is no wrong answer.
     *
     * Beyond its schema, UserAccounts::OPERATION: what handedErrors() refuses,
     * and a cookie cookieErrors() does.
     *
     * @param array<array-key, mixed> $fields what the request sent, as it holds them
     * @return array{status: int, code: string, message: string, data?: array<string, mixed>, errors?: list<array{field: string, code: string, message: string}>, cookies?: list<array{name: string, value: string, max_age: int}>, retry_after?: int}|null
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     * @throws LogicException when the name has not the shape of one, or the user id is not one
     */
    public function operation(string $name, #[\SensitiveParameter] array $fields, ?string $userId, #[\SensitiveParameter] UserRequest $request): ?array
    {
        self::expect(self::isOperationName($name), 'operation() is handed a name of an operation\'s shape');
        self::expect($userId === null || self::isUserId($userId), 'operation() is handed a user id, or none');
        $implementation = $this->implementation();
        if (!$implementation instanceof UserAccounts) {
            return null;
        }
        $answer = self::ask('operation', static fn (): array => $implementation->operation($name, $fields, $userId, $request));
        [$errors, $shaped] = self::handedErrors('operation', UserAccounts::OPERATION, $answer);
        if ($shaped) {
            $errors = [...$errors, ...self::cookieErrors($answer['cookies'] ?? [], $request->https)];
        }
        self::refuse('operation', $errors);
        $this->keepCookies($request, $answer['cookies'] ?? []);
        return $answer;
    }

    /**
     * Tells whether the implementation keeps who belongs to a project: whether it implements UserMemberships.
     *
     * @throws UserContractException when the implementation can't be used
     */
    public function keepsMemberships(): bool
    {
        return $this->implementation() instanceof UserMemberships;
    }

    /**
     * Hands a member command to the implementation, and returns its answer once checked in its general shape; null when the implementation keeps no members, which is no wrong answer.
     *
     * Beyond its schema, UserMemberships::MEMBERSHIP: what handedErrors() refuses.
     *
     * @param array<string, mixed> $fields the command's fields, checked against what it declares
     * @return array{status: int, code: string, message: string, data?: array<string, mixed>, errors?: list<array{field: string, code: string, message: string}>, retry_after?: int}|null
     * @throws UserContractException when the implementation can't be used, or its answer is wrong
     * @throws LogicException when the name is no command's, the user id is not one, or the project's id is not one
     */
    public function membership(string $name, array $fields, string $userId, ?string $project): ?array
    {
        self::expect(self::matches(self::COMMAND_NAME, $name), 'membership() is handed a command\'s name');
        self::expect(self::isUserId($userId), 'membership() is handed a user id');
        self::expect($project === null || self::isProject($project), 'membership() is handed a project\'s id, or none');
        $implementation = $this->implementation();
        if (!$implementation instanceof UserMemberships) {
            return null;
        }
        $answer = self::ask('membership', static fn (): array => $implementation->membership($name, $fields, $userId, $project));
        self::refuse('membership', self::handedErrors('membership', UserMemberships::MEMBERSHIP, $answer)[0]);
        return $answer;
    }

    /**
     * Tells whether a value has the shape of an operation's name, as the contract shapes one: all a name has to have, the names being free. It asks nothing of the implementation.
     */
    public static function isOperationName(mixed $value): bool
    {
        return is_string($value) && Schema::isUtf8($value) && self::validator('operation name', UserCapabilities::OPERATION_NAME)->check($value) === [];
    }

    /**
     * Returns the implementation, loaded and checked the first time it is asked for.
     *
     * @throws UserContractException when it can't be used, the first time and each time after
     */
    private function implementation(): object
    {
        if ($this->implementation !== null) {
            return $this->implementation;
        }
        if ($this->broken !== null) {
            throw $this->broken;
        }
        try {
            return $this->implementation = $this->load();
        } catch (UserContractException $broken) {
            $this->broken = $broken;
            throw $broken;
        }
    }

    /**
     * Runs the entry, in a scope of its own, and checks what it returns: an object, of the three required interfaces, that keeps this engine's version of the contract.
     *
     * @throws UserContractException when it isn't
     */
    private function load(): object
    {
        $entry = $this->entry();
        if (!is_file($entry) || !is_readable($entry)) {
            throw new UserContractException('The user interface\'s entry ' . $entry . ' is not a file that can be read.');
        }
        try {
            $implementation = self::alone(static fn (): mixed => (static fn (string $file): mixed => require $file)($entry));
        } catch (Throwable $thrown) {
            throw new UserContractException('The user interface\'s entry ' . $entry . ' did not load: ' . self::thrown($thrown) . '.');
        }
        if (!is_object($implementation)) {
            throw new UserContractException('The user interface\'s entry ' . $entry . ' returned ' . get_debug_type($implementation) . ', not an object.');
        }
        $missing = array_values(array_filter(self::REQUIRED, static fn (string $interface): bool => !$implementation instanceof $interface));
        if ($missing !== []) {
            throw new UserContractException('The user interface\'s implementation, ' . get_debug_type($implementation) . ' from ' . $entry . ', does not implement ' . implode(' nor ', $missing) . '.');
        }
        $version = self::ask('contract', static fn (): int => $implementation->contract());
        if ($version !== self::CONTRACT) {
            throw new UserContractException(
                'The user interface\'s answer to contract() is wrong: contract.version at "" (it keeps version ' . $version . ' of the contract; this engine keeps version ' . self::CONTRACT . ').',
                'contract()',
                [self::error('', 'contract.version')]
            );
        }
        return $implementation;
    }

    /**
     * Returns what a method of the implementation answers; what it throws stops the request, its message left out.
     *
     * @throws UserContractException when the method throws
     */
    private static function ask(string $method, Closure $call): mixed
    {
        try {
            return self::alone($call);
        } catch (Throwable $thrown) {
            throw new UserContractException(
                'The user interface\'s answer to ' . $method . '() is wrong: contract.threw at "" (' . self::thrown($thrown) . ').',
                $method . '()',
                [self::error('', 'contract.threw')]
            );
        }
    }

    /**
     * Runs a call into the implementation and returns what it returns, leaving nothing else of it behind: what it printed is thrown away, and the response's headers and status are put back as they were before the call.
     *
     * An implementation sends nothing by itself: a header it sets with
     * header() or setcookie(), a cookie PHP's own session sends for it, a
     * status and a printed text are all dropped here, whatever the call
     * returns or throws. What it wants a browser to keep, it asks for in its
     * answer's cookies. Once the response's headers have left, nothing can
     * be taken back, and nothing is tried.
     */
    private static function alone(Closure $call): mixed
    {
        $headers = headers_list();
        $status = http_response_code();
        $level = ob_get_level();
        ob_start();
        try {
            return $call();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            if (!headers_sent()) {
                if (headers_list() !== $headers) {
                    header_remove();
                    foreach ($headers as $line) {
                        header($line, false);
                    }
                }
                if (is_int($status) && http_response_code() !== $status) {
                    http_response_code($status);
                }
            }
        }
    }

    /**
     * Describes what the implementation threw by its class and where, never by its message, which may hold anything, a password or a line of its code included.
     */
    private static function thrown(Throwable $thrown): string
    {
        return get_debug_type($thrown) . ', thrown at ' . $thrown->getFile() . ':' . $thrown->getLine() . '; its message is not kept';
    }

    /**
     * Keeps cookies a checked answer asks for, after those the request's answers asked for before.
     *
     * @param list<array{name: string, value: string, max_age: int}> $cookies
     */
    private function keepCookies(#[\SensitiveParameter] UserRequest $request, #[\SensitiveParameter] array $cookies): void
    {
        $this->cookies[$request] = [...($this->cookies[$request] ?? []), ...$cookies];
    }

    /**
     * Returns the errors of an answer against a schema of the contract: a value that isn't JSON's, alone; otherwise the schema's errors; otherwise each number that isn't an integer, in the part of the answer given or the whole of it. Each error's pointer is cut to what the contract names.
     *
     * @param array<string, mixed> $schema
     * @param array<array-key, mixed> $answer
     * @param array<array-key, mixed>|null $integers the part of the answer whose numbers are integers, when it is not the whole
     * @return list<array{field: string, code: string}>
     */
    private static function shapeErrors(string $name, array $schema, array $answer, ?array $integers = null): array
    {
        $outside = Schema::firstNotJson($answer);
        if ($outside !== null) {
            return [self::error(self::cut($answer, $outside), 'contract.not_json')];
        }
        $errors = [];
        foreach (self::validator($name, $schema)->check($answer) as $error) {
            $errors[] = self::error(self::cut($answer, $error['field']), $error['code']);
        }
        if ($errors !== []) {
            return $errors;
        }
        // The contract's numbers are integers, which a PHP answer holds as
        // int: JSON Schema counts 2.0 an integer, the contract doesn't, so
        // that the engine never writes a number from a float.
        foreach (self::floats($integers ?? $answer, '') as $field) {
            $errors[] = self::error(self::cut($answer, $field), 'validation.type');
        }
        return $errors;
    }

    /**
     * Returns the errors of an answer the engine hands on without reading its data, and whether its shape is right: those of its schema, then a status of 204, 205 or from 300 to 399, which a body can't follow, and data that is a list.
     *
     * Its data is any JSON values: a number of it may be no integer.
     *
     * @param array<string, mixed> $schema
     * @param array<array-key, mixed> $answer
     * @return array{0: list<array{field: string, code: string}>, 1: bool}
     */
    private static function handedErrors(string $method, array $schema, #[\SensitiveParameter] array $answer): array
    {
        $errors = self::shapeErrors($method, $schema, $answer, array_diff_key($answer, ['data' => true]));
        if ($errors !== []) {
            return [$errors, false];
        }
        if (($answer['status'] >= 300 && $answer['status'] < 400) || $answer['status'] === 204 || $answer['status'] === 205) {
            $errors[] = self::error('/status', 'contract.status');
        }
        if (($answer['data'] ?? []) !== [] && array_is_list($answer['data'])) {
            $errors[] = self::error('/data', 'validation.type');
        }
        return [$errors, true];
    }

    /**
     * Returns the errors of a list of cookies whose shape is checked, for a request over HTTPS or not: each cookie that names a cookie named before it, whose name a browser takes only over HTTPS on a request that isn't, or whose Set-Cookie line is longer than every browser keeps.
     *
     * A browser drops such a cookie without a word, so it is a wrong answer:
     * a name with the __Host- or __Secure- prefix, in any case, over plain
     * HTTP; a line, the cookie's name, value and attributes as the engine
     * sends them, over UserRecognition::COOKIE_BYTES. Its lifetime's bound,
     * UserRecognition::COOKIE_MAX_AGE, is its schema's.
     *
     * @param list<array{name: string, value: string, max_age: int}> $cookies
     * @return list<array{field: string, code: string}>
     */
    private static function cookieErrors(#[\SensitiveParameter] array $cookies, bool $https): array
    {
        $errors = [];
        $seen = [];
        foreach ($cookies as $index => $cookie) {
            if (isset($seen[$cookie['name']])) {
                $errors[] = self::error('/cookies/' . $index . '/name', 'contract.duplicate');
            }
            $seen[$cookie['name']] = true;
            $prefixed = array_filter(self::HTTPS_PREFIXES, static fn (string $prefix): bool => str_starts_with(strtolower($cookie['name']), $prefix));
            if (!$https && $prefixed !== []) {
                $errors[] = self::error('/cookies/' . $index . '/name', 'contract.https_only');
            }
            if (strlen(self::cookieLine($cookie, $https)) > UserRecognition::COOKIE_BYTES) {
                $errors[] = self::error('/cookies/' . $index, 'contract.cookie_too_large');
            }
        }
        return $errors;
    }

    /**
     * Returns the errors of the agent identify()'s answer names, the answer's shape checked: with nobody, with a token, with a cookie to set or clear, for a request that isn't of the surface api, or from an implementation that doesn't keep UserAgentAccess. When it names none: a person named for a bearer that begins as an agent's token does, by an implementation that keeps that part.
     *
     * An agent is a credential that counts for less than its person: with
     * nobody it has no person to stay under; a token is for a page, which no
     * agent is served; a cookie would make a session of it; and without the part
     * that says what it may do, nothing would hold it. Where agents are known,
     * such a bearer is read first and alone, so a person named for it is an agent
     * that was left out, and the program would be taken for them, whole.
     *
     * @param array{user_id: string|null, token: string|null, cookies: list<array{name: string, value: string, max_age: int}>, agent: array{id: string, name: string, budget: int|null}|null} $answer
     * @return list<array{field: string, code: string}>
     */
    private static function agentErrors(#[\SensitiveParameter] array $answer, #[\SensitiveParameter] UserRequest $request, bool $kept): array
    {
        if ($answer['agent'] === null) {
            return $kept && $answer['user_id'] !== null && $request->surface === 'api' && $request->agentToken() !== null ? [self::error('/agent', 'contract.agent_left_out')] : [];
        }
        $wrong = [
            'contract.agent_without_user' => $answer['user_id'] === null,
            'contract.agent_with_token' => $answer['token'] !== null,
            'contract.agent_with_cookies' => $answer['cookies'] !== [],
            'contract.agent_on_page' => $request->surface !== 'api',
            'contract.not_implemented' => !$kept,
        ];
        return array_map(static fn (string $code): array => self::error('/agent', $code), array_keys(array_filter($wrong)));
    }

    /**
     * Returns the pointer to each float of a value, at any depth, in its order.
     *
     * @return list<string>
     */
    private static function floats(mixed $value, string $field): array
    {
        if (is_float($value)) {
            return [$field];
        }
        $found = [];
        foreach (is_array($value) ? $value : [] as $name => $item) {
            array_push($found, ...self::floats($item, $field . '/' . Schema::escape((string) $name)));
        }
        return $found;
    }

    /**
     * Returns a pointer into an answer cut before its first step that would name what the answer holds rather than what the contract does: a member's name the contract doesn't name, or what isn't an index of a list the answer holds there.
     *
     * The error then points to the value that holds what was cut. A name the
     * contract names is kept, even where the answer lacks the member: a
     * required member missing is pointed to by its name.
     *
     * @param array<array-key, mixed> $answer
     */
    private static function cut(array $answer, string $field): string
    {
        $kept = '';
        $value = $answer;
        foreach ($field === '' ? [] : explode('/', substr($field, 1)) as $step) {
            $name = str_replace(['~1', '~0'], ['/', '~'], $step);
            if (is_array($value) && array_is_list($value)) {
                if (preg_match('/^(0|[1-9][0-9]*)\z/', $name) !== 1 || !array_key_exists((int) $name, $value)) {
                    break;
                }
                $value = $value[(int) $name];
            } elseif (isset(self::names()[$name])) {
                $value = is_array($value) && array_key_exists($name, $value) ? $value[$name] : null;
            } else {
                break;
            }
            $kept .= '/' . $step;
        }
        return $kept;
    }

    /**
     * Returns every member's name the contract's schemas name, as keys.
     *
     * @return array<string, true>
     */
    private static function names(): array
    {
        static $names = null;
        if ($names === null) {
            $names = self::declared(UserAccounts::OPERATION) + self::declared(UserMemberships::MEMBERSHIP);
            foreach (self::ANSWERS as $schema) {
                $names += self::declared($schema);
            }
        }
        return $names;
    }

    /**
     * Returns the members' names a schema names in its properties, at any depth, as keys.
     *
     * @param array<string, mixed> $schema
     * @return array<string, true>
     */
    private static function declared(array $schema): array
    {
        $names = [];
        foreach ($schema['properties'] ?? [] as $name => $member) {
            $names[$name] = true;
            $names += self::declared($member);
        }
        if (isset($schema['items'])) {
            $names += self::declared($schema['items']);
        }
        return $names;
    }

    /**
     * Throws when an answer has errors: the exception names the method, then each error's code and pointer, the first NAMED of them, and no value.
     *
     * @param list<array{field: string, code: string}> $errors
     * @throws UserContractException when there is one error at least
     */
    private static function refuse(string $method, array $errors): void
    {
        if ($errors === []) {
            return;
        }
        $unique = [];
        foreach ($errors as $error) {
            $unique[$error['code'] . ' at "' . $error['field'] . '"'] = $error;
        }
        $named = array_slice(array_keys($unique), 0, self::NAMED);
        $more = count($unique) - count($named);
        throw new UserContractException(
            'The user interface\'s answer to ' . $method . '() is wrong: ' . implode('; ', $named) . ($more > 0 ? '; and ' . $more . ' more' : '') . '.',
            $method . '()',
            array_values($unique)
        );
    }

    /**
     * Returns the validator of a schema of the contract, built the first time it is asked for under its name.
     *
     * @param array<string, mixed> $schema
     */
    private static function validator(string $name, array $schema): Schema
    {
        static $built = [];
        return $built[$name] ??= new Schema($schema, 'the user interface\'s ' . $name);
    }

    /**
     * Tells whether a value is a user id, as the contract shapes one. It asks nothing of the implementation.
     */
    public static function isUserId(mixed $value): bool
    {
        return is_string($value) && Schema::isUtf8($value) && self::validator('user id', UserRecognition::USER_ID)->check($value) === [];
    }

    /**
     * Tells whether a value is an agent's id, as the contract shapes one. It asks nothing of the implementation.
     */
    public static function isAgentId(mixed $value): bool
    {
        return is_string($value) && Schema::isUtf8($value) && self::validator('agent id', UserRecognition::AGENT_ID)->check($value) === [];
    }

    /**
     * Tells whether a value is a project's id, as the contract shapes one.
     */
    private static function isProject(mixed $value): bool
    {
        return is_string($value) && Schema::isUtf8($value) && self::validator('project id', UserAccess::PROJECT)->check($value) === [];
    }

    /**
     * Tells whether a value is a preference's name, as the contract shapes one.
     */
    private static function isPreferenceName(mixed $value): bool
    {
        return is_string($value) && Schema::isUtf8($value) && self::validator('preference name', UserPreferences::NAME)->check($value) === [];
    }

    /**
     * Tells whether a value is a preference's value, as the contract shapes one.
     */
    private static function isPreferenceValue(mixed $value): bool
    {
        return is_string($value) && Schema::isUtf8($value) && self::validator('preference value', UserPreferences::VALUE)->check($value) === [];
    }

    /**
     * Tells whether a value is a text that matches one of the engine's own name patterns, whole.
     */
    private static function matches(string $pattern, mixed $value): bool
    {
        return is_string($value) && preg_match("\xFF" . $pattern . "\xFF", $value) === 1;
    }

    /**
     * Tells whether something is at a path, a file, a folder or a symbolic link, and throws when that can't be told: a path counts as empty only when it surely is.
     *
     * A path is surely empty when the folder that would hold it can be
     * searched and doesn't hold it, or when that folder is itself surely
     * missing, the same rule applied to it up to a folder that can be
     * searched. A folder that can't be searched, or something that is no
     * folder on the way, can't tell: what can't be seen is never taken for
     * what isn't there. A symbolic link is something, whatever it points to.
     *
     * @throws RuntimeException when whether something is at the path can't be told
     */
    private static function present(string $path): bool
    {
        clearstatcache();
        if (file_exists($path) || is_link($path)) {
            return true;
        }
        $folder = dirname($path);
        // A folder ending in /. is searched to be stat'ed: it answers only for
        // a folder that may be searched.
        while (!is_dir($folder . '/.')) {
            if (file_exists($folder) || is_link($folder) || dirname($folder) === $folder) {
                throw new RuntimeException('whether something is at the path can\'t be told');
            }
            $folder = dirname($folder);
        }
        return false;
    }

    /**
     * Fails when the engine's own code calls the user interface otherwise than the contract says: an operation's name, a user id, an agent's id, a project's id, the ids describe() is asked about, the commands allowed() and agentAllowed() are asked about, the projects stars() is answered among, a member command's name, a number of bytes, a star, a storage or an agent's access asked of an implementation that keeps none.
     *
     * @throws LogicException when the condition is false
     */
    private static function expect(bool $condition, string $what): void
    {
        if (!$condition) {
            throw new LogicException('The engine called the user interface otherwise than the contract says: ' . $what . '.');
        }
    }

    /**
     * Returns an error of an answer: its pointer and its code.
     *
     * @return array{field: string, code: string}
     */
    private static function error(string $field, string $code): array
    {
        return ['field' => $field, 'code' => $code];
    }
}
