# PromptGit

## General description
So .. I'm hosting a range of Git repositories on my own server, and needed a proper web-based frontend. I suppose there are quite a few available, but I wanted something that was adapted to my specific needs. 

First of all, and as hinted at by the name: This is AI-generated (Gemini + a little bit of Claude) - primarily to get something up and running quickly, so I can focus on other and more exciting projects. Still, the *functionality* pretty much aligns with what I would have "hand-crafted" given the time.

The solution is designed to run on a Linux/Unix-style server, and I have not even tested it on Windows. Not many requirements - beyond PHP and a web server. No internal user handling - with this being "private", and tuned for my own use - so basic logins are handled by the web server. 

I quite intentionally wanted the Git repositories themselves to be "standard" and separate from the frontend logic - meaning that the little there is of Git-logic internally is accessed through Git's own command-line tools.

The configuration is pretty straightforward - with just a few parameters at the top of the PHP-file. The Git-repositories themselves are normally created by "git init --bare". These may be placed in subdirectories - which are handled as "groups" by the solution.

![PromptGit screenshot: repository list for a group, with create bare repo, descriptions, last activity and ZIP downloads](docs/PromptGit.png)

