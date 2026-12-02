<form method="POST" action="{{ route(config('cognito.routes.name_prefix').'logout') }}">@csrf<button type="submit">Sign out</button></form>
