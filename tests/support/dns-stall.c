#define _GNU_SOURCE
#include <dlfcn.h>
#include <fcntl.h>
#include <netdb.h>
#include <stdlib.h>
#include <string.h>
#include <time.h>
#include <unistd.h>

/* Append each event atomically, without retaining a fixture-owned file descriptor. */
static void record_event(const char *path, char event)
{
    int fd = open(path, O_WRONLY | O_APPEND | O_CLOEXEC);
    if (fd < 0 || write(fd, &event, 1) != 1 || close(fd) != 0)
        abort();
}

int getaddrinfo(const char *node, const char *service, const struct addrinfo *hints, struct addrinfo **result)
{
    int (*system_getaddrinfo)(const char *, const char *, const struct addrinfo *, struct addrinfo **) =
        dlsym(RTLD_NEXT, "getaddrinfo");

    if (node == NULL || strcmp(node, "sdk-resolver-stall.invalid") != 0)
        return system_getaddrinfo(node, service, hints, result);

    const char *release = getenv("VAT_SDK_DNS_RELEASE");
    const char *events = getenv("VAT_SDK_DNS_EVENTS");
    if (release == NULL || events == NULL)
        abort();

    if (access(release, F_OK) == 0)
        return system_getaddrinfo("127.0.0.1", service, hints, result);

    record_event(events, 'S');
    for (int poll = 0; poll < 1500 && access(release, F_OK) != 0; ++poll) {
        struct timespec delay = { 0, 10000000 };
        nanosleep(&delay, NULL);
    }
    record_event(events, 'E');
    return EAI_AGAIN;
}
