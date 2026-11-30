#define _GNU_SOURCE
#include <dlfcn.h>
#include <netdb.h>
#include <string.h>
#include <time.h>

int getaddrinfo(const char *node, const char *service, const struct addrinfo *hints, struct addrinfo **result)
{
    if (node != NULL && strcmp(node, "sdk-resolver-stall.invalid") == 0) {
        struct timespec delay = { 3, 0 };
        nanosleep(&delay, NULL);
        return EAI_AGAIN;
    }

    int (*system_getaddrinfo)(const char *, const char *, const struct addrinfo *, struct addrinfo **) =
        dlsym(RTLD_NEXT, "getaddrinfo");
    return system_getaddrinfo(node, service, hints, result);
}
