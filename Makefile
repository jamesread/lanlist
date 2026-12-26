phpcs:
	./vendor/bin/phpcs

phpstan:
	./vendor/bin/phpstan analyse -c phpstan.neon

test: test-direct test-router test-python

# Each request runs its .php file directly, as nginx does today.
test-direct:
	./vendor/bin/phpunit

# Every request goes through public/router.php, as it will once nginx sends requests there.
test-router:
	LANLIST_TEST_ROUTER=1 ./vendor/bin/phpunit

# The crawler scripts' URL guard (scripts/safe_fetch.py).
test-python:
	python3 -I -m unittest discover -s tests/python

# docs/openapi.json, the copy of GET /api/v1/openapi.json (src/Api/V1/OpenApi.php).
openapi:
	php -r 'require "vendor/autoload.php"; echo Lanlist\Api\V1\OpenApi::json();' > docs/openapi.json
