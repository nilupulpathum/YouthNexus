<?php

class App {
    /** Only public instance actions declared by application controllers are routes.
     * Keep inherited application actions (Manageassets/Annualaudit aliases),
     * including Announcements::view; never expose base Controller helpers.
     */
    public static function routeAction(string $class, string $method, int $argumentCount): bool {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $method)
            || !is_subclass_of($class, Controller::class)
            || !method_exists($class, $method)) return false;
        $action = new ReflectionMethod($class, $method);
        return $action->isPublic() && !$action->isStatic()
            && !$action->isConstructor() && !$action->isDestructor()
            && $action->getDeclaringClass()->getName() !== Controller::class
            && $argumentCount >= $action->getNumberOfRequiredParameters();
    }

    public function loadController() {
        $url = $_GET['url'] ?? 'home';
        if (!is_string($url)) { $this->notFound(); return; }
        $URL = explode('/', trim($url, '/'));
        $name = $URL[0] === '' ? 'home' : $URL[0];
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $name)) { $this->notFound(); return; }
        $controllerName = ucfirst(strtolower($name));
        $filename = __DIR__ . '/../controllers/' . $controllerName . '.php';
        if (!is_file($filename)) {
            // Preserve mixed-case controller filenames on case-sensitive hosts.
            foreach (glob(__DIR__ . '/../controllers/*.php') as $candidate) {
                if (strcasecmp(basename($candidate), $controllerName . '.php') === 0) { $filename = $candidate; break; }
            }
        }
        if (!is_file($filename)) { $this->notFound(); return; }
        require_once $filename;
        $method = strtolower($URL[1] ?? 'index');
        if ($method === '') $method = 'index';
        $params = array_slice($URL, 2);
        if (!self::routeAction($controllerName, $method, count($params))) { $this->notFound(); return; }
        $controller = new $controllerName;
        if ($controllerName !== 'Auth') {
            // P0.1: refresh the cached Club role and hierarchy together
            // before protected dispatch. Anonymous and non-Club flows pass
            // through unchanged; denial happens in the Club guards.
            ClubSession::refresh($controller);
        }
        call_user_func_array([$controller, $method], $params);
    }

    private function notFound(): void {
        http_response_code(404);
        require_once __DIR__ . '/../controllers/_404.php';
        (new _404())->index();
    }
}
