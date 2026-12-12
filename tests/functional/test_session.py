"""Check the server clock independently of browser cookie expiration."""
import subprocess
import tempfile


def check(lab):
    with tempfile.TemporaryDirectory() as sessions:
        subprocess.run([
            'php', '-d', f'session.save_path={sessions}', '-d', 'session.gc_probability=0',
            '-d', 'zend.assertions=1', '-d', 'assert.exception=1', '-r', """
            require 'inc/helpers/helpers.php';
            $config = ['app' => ['session_lifetime' => 600]];
            start_session($config);
            $_SESSION['user'] = ['id' => 2];
            $first = session_id();
            $csrf = csrf_token();
            session_write_close();

            start_session($config);
            assert(user_id() === 2 && session_id() === $first);
            $_POST['csrf'] = $csrf;
            assert(csrf_check());
            $_POST['csrf'] = [];
            assert(!csrf_check());
            $_POST['csrf'] = $csrf;
            $_SESSION['__regenerated'] = time() - 600;
            session_write_close();

            start_session($config);
            assert(user_id() === null && session_id() !== $first);
            assert(csrf_token() !== $csrf && !csrf_check());
            $_SESSION['user'] = ['id' => 3];
            $_SESSION['__regenerated'] = time() - 3600;
            session_write_close();

            start_session(['app' => ['session_lifetime' => 0]]);
            assert(user_id() === 3);
            session_destroy();
            """
        ], check=True)
