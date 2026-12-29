import sys,subprocess,json
D='/tmp/claude-1000/s/348160042521/scratchpad/lists/'
for raw in sys.argv[1:]:
    s=raw.encode().decode('unicode_escape')+'\n'
    js=subprocess.run(['node',D+'js.js'],input=s,capture_output=True,text=True).stdout
    def php(repo):
        return subprocess.run(['php','-r','require "%s/vendor/autoload.php"; echo (new Djot\\DjotConverter())->convert(stream_get_contents(STDIN));'%repo],input=s,capture_output=True,text=True).stdout
    m=php('/tmp/djot-php-lists-master'); b=php('/tmp/djot-php-lists')
    print(f"== {raw!r}  master={'OK' if m==js else 'DIFF'} branch={'OK' if b==js else 'DIFF'}")
    if '-v' in sys.argv[0:0] or b!=js or m!=js:
        print('-- js\n'+js+'-- master\n'+m+'-- branch\n'+b)
