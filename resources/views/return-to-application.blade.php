<form class="return-to-application" method="post" action="{{ route(config('cognito.routes.name_prefix').'settings.return') }}">
    @csrf
    <button type="submit">Back to application</button>
</form>
