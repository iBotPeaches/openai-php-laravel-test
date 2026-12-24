<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Upload a file to OpenAI</title>
    <style>
        body { font: 16px/1.5 system-ui, sans-serif; max-width: 44rem; margin: 3rem auto; padding: 0 1rem; }
        label { display: block; margin-top: 1rem; font-weight: 600; }
        select, input[type=file] { width: 100%; margin-top: .25rem; font: inherit; }
        button { margin-top: 1.5rem; padding: .5rem 1.25rem; font: inherit; }
        pre { background: #f4f4f5; padding: 1rem; overflow-x: auto; white-space: pre-wrap; }
    </style>
</head>
<body>
    <h1>Upload a file to OpenAI</h1>
    <p>Pick a file, where it goes and how the controller hands it to the client.</p>

    <form id="upload" method="post" action="/upload" enctype="multipart/form-data">
        <label for="file">File(s)</label>
        <input id="file" type="file" name="file[]" multiple required>

        <label for="endpoint">Endpoint</label>
        <select id="endpoint" name="endpoint">
            @foreach ($endpoints as $key => $label)
                <option value="{{ $key }}">{{ $key }} — {{ $label }}</option>
            @endforeach
        </select>

        <label for="way">File parameter</label>
        <select id="way" name="way">
            @foreach ($ways as $key => $label)
                <option value="{{ $key }}">{{ $key }} — {{ $label }}</option>
            @endforeach
        </select>

        <button type="submit">Upload</button>
    </form>

    <pre id="result" hidden></pre>

    <script>
        document.getElementById('upload').addEventListener('submit', async (event) => {
            event.preventDefault();

            const result = document.getElementById('result');
            result.hidden = false;
            result.textContent = 'Uploading…';

            const response = await fetch(event.target.action, {
                method: 'POST',
                body: new FormData(event.target),
                headers: { Accept: 'application/json' },
            });

            result.textContent = JSON.stringify(await response.json(), null, 2);
        });
    </script>
</body>
</html>
